<?php

namespace App\Actions\Time;

use App\Models\Company;
use App\Models\Project;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\LazyCollection;

/**
 * One month of time entries, filtered and seen through TimeEntry::visibleTo(). Built by BuildTimeReport, which
 * authorizes the viewer.
 *
 * Entries on trashed tasks are left out: deleting a task moves its time to the trash with it.
 *
 * @phpstan-type Sums array{minutes: int, billable_minutes: int, entries: int}
 */
class TimeReport
{
    /**
     * The aggregate columns every total selects.
     */
    private const string SUM_COLUMNS = 'count(*) as entries, coalesce(sum(time_entries.minutes), 0) as minutes, '
        .'coalesce(sum(case when time_entries.billable then time_entries.minutes else 0 end), 0) as billable_minutes';

    public function __construct(
        public readonly User $viewer,
        public readonly CarbonImmutable $month,
        public readonly ?int $companyId,
        public readonly ?int $projectId,
        public readonly ?int $userId,
        public readonly string $billable,
    ) {}

    /**
     * The filters as BuildTimeReport accepts them.
     *
     * @return array{month: string, company_id: int|null, project_id: int|null, user_id: int|null, billable: string}
     */
    public function filters(): array
    {
        return [
            'month' => $this->month->format('Y-m'),
            'company_id' => $this->companyId,
            'project_id' => $this->projectId,
            'user_id' => $this->userId,
            'billable' => $this->billable,
        ];
    }

    /**
     * The filtered entries with everything a report row shows, oldest first.
     *
     * @return Builder<TimeEntry>
     */
    public function query(): Builder
    {
        return $this->filtered()
            ->with(['user', 'task.taskList', 'project.company'])
            ->orderBy('time_entries.spent_on')
            ->orderBy('time_entries.id');
    }

    /**
     * The total minutes, billable minutes, non-billable minutes and number of entries.
     *
     * @return array{minutes: int, billable_minutes: int, non_billable_minutes: int, entries: int}
     */
    public function totals(): array
    {
        $row = $this->filtered()->toBase()->selectRaw(self::SUM_COLUMNS)->first();

        $minutes = (int) ($row->minutes ?? 0);
        $billableMinutes = (int) ($row->billable_minutes ?? 0);

        return [
            'minutes' => $minutes,
            'billable_minutes' => $billableMinutes,
            'non_billable_minutes' => $minutes - $billableMinutes,
            'entries' => (int) ($row->entries ?? 0),
        ];
    }

    /**
     * Totals per project (by company, then name) and, within each project, per task (by title).
     *
     * @return list<array{project: Project, minutes: int, billable_minutes: int, entries: int, tasks: list<array{task: Task, minutes: int, billable_minutes: int, entries: int}>}>
     */
    public function byProjectAndTask(): array
    {
        $rows = $this->filtered()
            ->toBase()
            ->select(['time_entries.project_id', 'time_entries.task_id'])
            ->selectRaw(self::SUM_COLUMNS)
            ->groupBy(['time_entries.project_id', 'time_entries.task_id'])
            ->get();

        $projects = Project::query()->with('company')->findMany($rows->pluck('project_id')->unique()->all())->keyBy('id');
        $tasks = Task::query()->findMany($rows->pluck('task_id')->unique()->all())->keyBy('id');

        $groups = [];

        foreach ($rows->groupBy('project_id') as $projectId => $taskRows) {
            $project = $projects->get($projectId);

            if (! $project instanceof Project) {
                continue;
            }

            $taskTotals = [];

            foreach ($taskRows as $taskRow) {
                $task = $tasks->get($taskRow->task_id);

                if ($task instanceof Task) {
                    $taskTotals[] = ['task' => $task, ...$this->sums($taskRow)];
                }
            }

            usort($taskTotals, fn (array $a, array $b): int => strnatcasecmp($a['task']->title, $b['task']->title));

            $groups[] = [
                'project' => $project,
                ...$this->sumOf($taskTotals),
                'tasks' => $taskTotals,
            ];
        }

        usort($groups, fn (array $a, array $b): int => [$a['project']->company->name, $a['project']->name] <=> [$b['project']->company->name, $b['project']->name]);

        return $groups;
    }

    /**
     * Totals per person, by name.
     *
     * @return list<array{user: User, minutes: int, billable_minutes: int, entries: int}>
     */
    public function byPerson(): array
    {
        $rows = $this->filtered()
            ->toBase()
            ->select('time_entries.user_id')
            ->selectRaw(self::SUM_COLUMNS)
            ->groupBy('time_entries.user_id')
            ->get();

        $users = User::query()->findMany($rows->pluck('user_id')->all())->keyBy('id');

        $groups = [];

        foreach ($rows as $row) {
            $user = $users->get($row->user_id);

            if ($user instanceof User) {
                $groups[] = ['user' => $user, ...$this->sums($row)];
            }
        }

        usort($groups, fn (array $a, array $b): int => strnatcasecmp($a['user']->name, $b['user']->name));

        return $groups;
    }

    /**
     * Totals per client company, by name.
     *
     * @return list<array{company: Company, minutes: int, billable_minutes: int, entries: int}>
     */
    public function byCompany(): array
    {
        $rows = $this->filtered()
            ->toBase()
            ->select('time_entries.project_id')
            ->selectRaw(self::SUM_COLUMNS)
            ->groupBy('time_entries.project_id')
            ->get();

        $projects = Project::query()->with('company')->findMany($rows->pluck('project_id')->all())->keyBy('id');

        /** @var array<int, list<array{minutes: int, billable_minutes: int, entries: int}>> $sumsByCompany */
        $sumsByCompany = [];
        $companies = [];

        foreach ($rows as $row) {
            $project = $projects->get($row->project_id);

            if ($project instanceof Project) {
                $companies[$project->company_id] = $project->company;
                $sumsByCompany[$project->company_id][] = $this->sums($row);
            }
        }

        $groups = [];

        foreach ($sumsByCompany as $companyId => $sums) {
            $groups[] = ['company' => $companies[$companyId], ...$this->sumOf($sums)];
        }

        usort($groups, fn (array $a, array $b): int => strnatcasecmp($a['company']->name, $b['company']->name));

        return $groups;
    }

    /**
     * Billable and non-billable hours for every day of the month, for the chart.
     *
     * @return list<array{date: string, billable: float, non_billable: float}>
     */
    public function dailySeries(): array
    {
        $rows = $this->filtered()
            ->toBase()
            ->select('time_entries.spent_on')
            ->selectRaw(self::SUM_COLUMNS)
            ->groupBy('time_entries.spent_on')
            ->get();

        $byDate = [];

        foreach ($rows as $row) {
            $date = CarbonImmutable::parse((string) $row->spent_on)->toDateString();
            $byDate[$date] = $this->sums($row);
        }

        $series = [];

        for ($day = $this->month; $day->lessThan($this->nextMonth()); $day = $day->addDay()) {
            $sums = $byDate[$day->toDateString()] ?? ['minutes' => 0, 'billable_minutes' => 0, 'entries' => 0];

            $series[] = [
                'date' => $day->toDateString(),
                'billable' => round($sums['billable_minutes'] / 60, 2),
                'non_billable' => round(($sums['minutes'] - $sums['billable_minutes']) / 60, 2),
            ];
        }

        return $series;
    }

    /**
     * One page of the entries, newest first.
     *
     * @return LengthAwarePaginator<int, TimeEntry>
     */
    public function entries(int $perPage = 25, string $pageName = 'page'): LengthAwarePaginator
    {
        return $this->filtered()
            ->with(['user', 'task.taskList', 'project.company'])
            ->orderByDesc('time_entries.spent_on')
            ->orderByDesc('time_entries.id')
            ->paginate($perPage, pageName: $pageName);
    }

    /**
     * Every entry, oldest first, loaded in chunks so an export never holds the whole month in memory.
     *
     * @return LazyCollection<int, TimeEntry>
     */
    public function lazyEntries(int $chunkSize = 500): LazyCollection
    {
        return $this->query()->lazy($chunkSize);
    }

    /**
     * @return Builder<TimeEntry>
     */
    private function filtered(): Builder
    {
        return TimeEntry::query()
            ->visibleTo($this->viewer)
            ->whereHas('task')
            ->where('time_entries.spent_on', '>=', $this->month->toDateString())
            ->where('time_entries.spent_on', '<', $this->nextMonth()->toDateString())
            ->when($this->companyId !== null, fn (Builder $query) => $query->whereIn(
                'time_entries.project_id',
                Project::query()->where('company_id', $this->companyId)->select('projects.id'),
            ))
            ->when($this->projectId !== null, fn (Builder $query) => $query->where('time_entries.project_id', $this->projectId))
            ->when($this->userId !== null, fn (Builder $query) => $query->where('time_entries.user_id', $this->userId))
            ->when($this->billable === 'billable', fn (Builder $query) => $query->where('time_entries.billable', true))
            ->when($this->billable === 'non_billable', fn (Builder $query) => $query->where('time_entries.billable', false));
    }

    private function nextMonth(): CarbonImmutable
    {
        return $this->month->addMonthNoOverflow();
    }

    /**
     * @return Sums
     */
    private function sums(object $row): array
    {
        return [
            'minutes' => (int) ($row->minutes ?? 0),
            'billable_minutes' => (int) ($row->billable_minutes ?? 0),
            'entries' => (int) ($row->entries ?? 0),
        ];
    }

    /**
     * @param  list<array{minutes: int, billable_minutes: int, entries: int}>  $rows
     * @return Sums
     */
    private function sumOf(array $rows): array
    {
        return [
            'minutes' => array_sum(array_column($rows, 'minutes')),
            'billable_minutes' => array_sum(array_column($rows, 'billable_minutes')),
            'entries' => array_sum(array_column($rows, 'entries')),
        ];
    }
}
