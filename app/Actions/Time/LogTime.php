<?php

namespace App\Actions\Time;

use App\Actions\Activity\RecordActivity;
use App\Actions\Time\Concerns\ValidatesTimeEntries;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class LogTime
{
    use ValidatesTimeEntries;

    public function __construct(private RecordActivity $recordActivity) {}

    /**
     * Record time spent on a task without a timer: 1 to 1,440 minutes on a day that is not in the future in the
     * user's timezone.
     *
     * @throws AuthorizationException when the user may not track time on the task
     * @throws ValidationException when the date, the minutes or the description is invalid (keys spent_on, minutes,
     *                             description)
     */
    public function handle(User $user, Task $task, CarbonInterface|string $spentOn, int $minutes, ?string $description, bool $billable): TimeEntry
    {
        Gate::forUser($user)->authorize('create', [TimeEntry::class, $task]);

        $validated = $this->validatedEntry($user, $spentOn, $minutes, $description, $billable);

        $entry = new TimeEntry([
            ...$validated,
            'task_id' => $task->id,
            'project_id' => $task->project_id,
        ]);
        $entry->user()->associate($user);

        DB::transaction(function () use ($entry, $user): void {
            $entry->save();

            $this->recordActivity->timeLogged($entry, $user);
        });

        return $entry;
    }
}
