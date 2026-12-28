<?php

namespace App\Actions\Time;

use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportOwnTime
{
    public function __construct(private TimeEntryCsv $csv) {}

    /**
     * Export the viewer's own time entries between two dates, both included, oldest first. Nobody else's entries are ever
     * included, not even for admins. Entries on tasks the viewer can no longer see keep their time but not the task's
     * details, as on the My time page.
     *
     * @throws AuthorizationException when time does not exist for the viewer (clients; 404)
     */
    public function handle(User $viewer, CarbonImmutable $from, CarbonImmutable $to): StreamedResponse
    {
        Gate::forUser($viewer)->authorize('viewAny', TimeEntry::class);

        $entries = TimeEntry::query()
            ->select('time_entries.*')
            ->visibleTo($viewer)
            ->whereBelongsTo($viewer)
            ->whereHas('task')
            ->where('spent_on', '>=', $from->toDateString())
            ->where('spent_on', '<', $to->addDay()->toDateString())
            ->with(['user', 'task.taskList', 'project.company'])
            ->addSelect(['task_is_visible' => Task::query()
                ->visibleTo($viewer)
                ->whereColumn('tasks.id', 'time_entries.task_id')
                ->selectRaw('count(*)')])
            ->orderBy('spent_on')
            ->orderBy('id')
            ->lazy(500);

        return $this->csv->download($entries, "my-time-{$from->toDateString()}-to-{$to->toDateString()}.csv");
    }
}
