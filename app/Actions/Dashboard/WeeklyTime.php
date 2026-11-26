<?php

namespace App\Actions\Dashboard;

use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * This week's logged time (Monday to Sunday on the viewer's calendar), read through TimeEntry::visibleTo(). Time does
 * not exist for clients, so both totals are null for them. Entries on trashed tasks are left out, as in the reports.
 *
 * @phpstan-type Totals array{minutes: int, billable_minutes: int}
 */
class WeeklyTime
{
    /**
     * Everyone's time this week, for viewers who may see time reports (admins); null for everyone else.
     *
     * @return Totals|null
     */
    public function forTeam(User $viewer, DueDateWindow $window): ?array
    {
        if (Gate::forUser($viewer)->denies('viewReports', TimeEntry::class)) {
            return null;
        }

        return $this->totals($this->entries($viewer, $window));
    }

    /**
     * The viewer's own time this week, for viewers who track time (admins and subcontractors); null for clients.
     *
     * @return Totals|null
     */
    public function forViewer(User $viewer, DueDateWindow $window): ?array
    {
        if (Gate::forUser($viewer)->denies('viewAny', TimeEntry::class)) {
            return null;
        }

        return $this->totals($this->entries($viewer, $window)->whereBelongsTo($viewer));
    }

    /**
     * @return Builder<TimeEntry>
     */
    private function entries(User $viewer, DueDateWindow $window): Builder
    {
        return TimeEntry::query()
            ->visibleTo($viewer)
            ->whereHas('task')
            ->where('time_entries.spent_on', '>=', $window->weekStart()->toDateString())
            ->where('time_entries.spent_on', '<', $window->nextWeekDate());
    }

    /**
     * @param  Builder<TimeEntry>  $entries
     * @return Totals
     */
    private function totals(Builder $entries): array
    {
        $row = $entries
            ->toBase()
            ->selectRaw('coalesce(sum(time_entries.minutes), 0) as minutes, '
                .'coalesce(sum(case when time_entries.billable then time_entries.minutes else 0 end), 0) as billable_minutes')
            ->first();

        return [
            'minutes' => (int) ($row->minutes ?? 0),
            'billable_minutes' => (int) ($row->billable_minutes ?? 0),
        ];
    }
}
