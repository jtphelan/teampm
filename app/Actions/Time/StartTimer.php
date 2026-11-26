<?php

namespace App\Actions\Time;

use App\Models\Task;
use App\Models\Timer;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class StartTimer
{
    public function __construct(private StopTimer $stopTimer) {}

    /**
     * Start the user's timer on a task. A user runs one timer at a time, so a timer running on another task is stopped
     * (and recorded) first, in the same transaction. Starting the task that is already running changes nothing.
     *
     * @throws AuthorizationException when the user may not track time on the task
     * @throws ValidationException when the description is too long
     */
    public function handle(User $user, Task $task, ?string $description = null, bool $billable = true): Timer
    {
        Gate::forUser($user)->authorize('trackTime', $task);

        $description = $description === null || trim($description) === '' ? null : trim($description);

        Validator::make(
            ['description' => $description],
            ['description' => ['nullable', 'string', 'max:255']],
        )->validate();

        return DB::transaction(function () use ($user, $task, $description, $billable): Timer {
            $running = Timer::query()->whereBelongsTo($user)->lockForUpdate()->first();

            if ($running !== null && $running->task_id === $task->id) {
                return $running;
            }

            if ($running !== null) {
                $this->stopTimer->handle($user);
            }

            return $user->timer()->create([
                'task_id' => $task->id,
                'started_at' => now()->startOfSecond(),
                'description' => $description,
                'billable' => $billable,
            ]);
        });
    }
}
