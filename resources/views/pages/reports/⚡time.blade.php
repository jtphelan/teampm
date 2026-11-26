<?php

use App\Actions\Time\BuildTimeReport;
use App\Actions\Time\Duration;
use App\Actions\Time\TimeReport;
use App\Actions\Time\UserTime;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/*
 * Admin-only monthly time report. Every filter lives in the query string, and the CSV export takes the same query
 * string. The numbers all come from BuildTimeReport, which authorizes the viewer and reads through
 * TimeEntry::visibleTo().
 */
new #[Title('Time report')] class extends Component
{
    use WithPagination;

    private const array GROUPS = ['project', 'person', 'company'];

    #[Url(except: '')]
    public string $month = '';

    #[Url(as: 'company', except: '')]
    public string $companyId = '';

    #[Url(as: 'project', except: '')]
    public string $projectId = '';

    #[Url(as: 'person', except: '')]
    public string $userId = '';

    #[Url(except: 'all')]
    public string $billable = 'all';

    #[Url(as: 'group', except: 'project')]
    public string $groupBy = 'project';

    public function mount(): void
    {
        Gate::authorize('viewReports', TimeEntry::class);

        $this->normalizeFilters();
    }

    public function updated(string $property): void
    {
        if ($property === 'companyId') {
            $this->projectId = $this->projects->contains('id', (int) $this->projectId) ? $this->projectId : '';
        }

        $this->normalizeFilters();
        $this->resetPage();
    }

    public function showMonth(string $month): void
    {
        $this->month = $month;
        $this->normalizeFilters();
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('companyId', 'projectId', 'userId', 'billable');
        $this->normalizeFilters();
        $this->resetPage();
    }

    #[Computed]
    public function report(): TimeReport
    {
        return app(BuildTimeReport::class)->handle($this->viewer(), [
            'month' => $this->month,
            'company_id' => $this->companyId,
            'project_id' => $this->projectId,
            'user_id' => $this->userId,
            'billable' => $this->billable,
        ]);
    }

    #[Computed]
    public function currentMonth(): string
    {
        return UserTime::currentMonth($this->viewer());
    }

    /**
     * @return array{minutes: int, billable_minutes: int, non_billable_minutes: int, entries: int}
     */
    #[Computed]
    public function totals(): array
    {
        return $this->report->totals();
    }

    /**
     * @return list<array{date: string, billable: float, non_billable: float}>
     */
    #[Computed]
    public function series(): array
    {
        return $this->report->dailySeries();
    }

    /**
     * The totals table rows for the chosen grouping.
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function groups(): array
    {
        return match ($this->groupBy) {
            'person' => $this->report->byPerson(),
            'company' => $this->report->byCompany(),
            default => $this->report->byProjectAndTask(),
        };
    }

    /**
     * @return LengthAwarePaginator<int, TimeEntry>
     */
    #[Computed]
    public function entries(): LengthAwarePaginator
    {
        return $this->report->entries(25);
    }

    /**
     * @return Collection<int, Company>
     */
    #[Computed]
    public function companies(): Collection
    {
        return Company::query()->orderBy('name')->get(['id', 'name', 'archived_at']);
    }

    /**
     * The projects to filter by, narrowed to the chosen company.
     *
     * @return Collection<int, Project>
     */
    #[Computed]
    public function projects(): Collection
    {
        return Project::query()
            ->when($this->companyId !== '', fn ($query) => $query->where('company_id', (int) $this->companyId))
            ->with('company:id,name')
            ->orderBy('name')
            ->get(['id', 'company_id', 'name', 'archived_at']);
    }

    /**
     * The people who track time: admins and subcontractors.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function people(): Collection
    {
        return User::query()
            ->whereIn('type', [UserType::Admin, UserType::Subcontractor])
            ->orderBy('name')
            ->get();
    }

    /**
     * The export link, carrying the current filters.
     */
    #[Computed]
    public function exportUrl(): string
    {
        return route('reports.time.export', array_filter([
            'month' => $this->report->month->format('Y-m'),
            'company' => $this->companyId,
            'project' => $this->projectId,
            'person' => $this->userId,
            'billable' => $this->billable === 'all' ? '' : $this->billable,
        ]));
    }

    private function normalizeFilters(): void
    {
        if ($this->month !== '' && (UserTime::parseMonth($this->month) === null || $this->month === $this->currentMonth)) {
            $this->month = '';
        }

        foreach (['companyId', 'projectId', 'userId'] as $property) {
            if (! ctype_digit($this->{$property})) {
                $this->{$property} = '';
            }
        }

        if (! in_array($this->billable, BuildTimeReport::BILLABLE_FILTERS, true)) {
            $this->billable = 'all';
        }

        if (! in_array($this->groupBy, self::GROUPS, true)) {
            $this->groupBy = 'project';
        }

        unset($this->report, $this->projects, $this->groups);
    }

    private function viewer(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
};
?>

@php
    $report = $this->report;
    $monthStart = $report->month;
    $isCurrentMonth = $monthStart->format('Y-m') === $this->currentMonth;
    $totals = $this->totals;
    $viewer = auth()->user();
    $hasFilters = $companyId !== '' || $projectId !== '' || $userId !== '' || $billable !== 'all';
@endphp

<div class="space-y-8">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <flux:heading size="xl" level="1">{{ __('Time report') }}</flux:heading>

        <flux:button icon="arrow-down-tray" :href="$this->exportUrl" data-test="export-csv">{{ __('Export CSV') }}</flux:button>
    </div>

    <div class="space-y-4">
        <div class="flex flex-wrap items-center gap-2" data-test="month-navigation">
            <flux:button.group>
                <flux:button size="sm" icon="chevron-left" wire:click="showMonth('{{ $monthStart->subMonthNoOverflow()->format('Y-m') }}')" :aria-label="__('Previous month')" />
                <flux:button size="sm" icon="chevron-right" wire:click="showMonth('{{ $monthStart->addMonthNoOverflow()->format('Y-m') }}')" :disabled="$isCurrentMonth" :aria-label="__('Next month')" />
            </flux:button.group>

            <flux:heading size="lg" level="2" class="tabular-nums">{{ $monthStart->format('F Y') }}</flux:heading>

            @unless ($isCurrentMonth)
                <flux:button size="sm" variant="ghost" wire:click="showMonth('')">{{ __('This month') }}</flux:button>
            @endunless
        </div>

        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" data-test="report-filters">
            <flux:select wire:model.live="companyId" :label="__('Company')">
                <flux:select.option value="">{{ __('All companies') }}</flux:select.option>

                @foreach ($this->companies as $company)
                    <flux:select.option :value="(string) $company->id" wire:key="company-option-{{ $company->id }}">{{ $company->name }}{{ $company->isArchived() ? ' ('.__('archived').')' : '' }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select wire:model.live="projectId" :label="__('Project')">
                <flux:select.option value="">{{ __('All projects') }}</flux:select.option>

                @foreach ($this->projects as $project)
                    <flux:select.option :value="(string) $project->id" wire:key="project-option-{{ $project->id }}">{{ $project->name }}{{ $companyId === '' ? ' · '.$project->company->name : '' }}{{ $project->isArchived() ? ' ('.__('archived').')' : '' }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select wire:model.live="userId" :label="__('Person')">
                <flux:select.option value="">{{ __('Everyone') }}</flux:select.option>

                @foreach ($this->people as $person)
                    <flux:select.option :value="(string) $person->id" wire:key="person-option-{{ $person->id }}">{{ $person->name }}{{ $person->isActive() ? '' : ' ('.__('deactivated').')' }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:field>
                <flux:label>{{ __('Billable') }}</flux:label>

                <flux:radio.group wire:model.live="billable" variant="segmented">
                    <flux:radio value="all" :label="__('All')" />
                    <flux:radio value="billable" :label="__('Billable')" />
                    <flux:radio value="non_billable" :label="__('Non-billable')" />
                </flux:radio.group>
            </flux:field>
        </div>

        @if ($hasFilters)
            <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="clearFilters">{{ __('Clear filters') }}</flux:button>
        @endif
    </div>

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" data-test="report-totals">
        <flux:card size="sm" class="space-y-1">
            <flux:text>{{ __('Total hours') }}</flux:text>
            <flux:heading size="xl" class="tabular-nums" data-test="total-hours">{{ Duration::hours($totals['minutes']) }}</flux:heading>
        </flux:card>

        <flux:card size="sm" class="space-y-1">
            <flux:text>{{ __('Billable hours') }}</flux:text>
            <flux:heading size="xl" class="tabular-nums" data-test="billable-hours">{{ Duration::hours($totals['billable_minutes']) }}</flux:heading>
        </flux:card>

        <flux:card size="sm" class="space-y-1">
            <flux:text>{{ __('Non-billable hours') }}</flux:text>
            <flux:heading size="xl" class="tabular-nums" data-test="non-billable-hours">{{ Duration::hours($totals['non_billable_minutes']) }}</flux:heading>
        </flux:card>

        <flux:card size="sm" class="space-y-1">
            <flux:text>{{ __('Entries') }}</flux:text>
            <flux:heading size="xl" class="tabular-nums" data-test="entry-count">{{ number_format($totals['entries']) }}</flux:heading>
        </flux:card>
    </div>

    <section class="space-y-4">
        <flux:heading size="lg" level="2">{{ __('Hours per day') }}</flux:heading>

        <flux:chart :value="$this->series" wire:key="report-chart-{{ md5(json_encode($report->filters())) }}" data-test="report-chart">
            <flux:chart.viewport class="aspect-[2/1] sm:aspect-[4/1]">
                <flux:chart.svg>
                    <flux:chart.stack width="70%">
                        <flux:chart.bar field="billable" class="text-sky-500 dark:text-sky-400" />
                        <flux:chart.bar field="non_billable" class="text-zinc-300 dark:text-zinc-500" radius="2 0" />
                    </flux:chart.stack>

                    <flux:chart.axis axis="x" field="date" :format="['month' => 'short', 'day' => 'numeric']">
                        <flux:chart.axis.tick />
                        <flux:chart.axis.line />
                    </flux:chart.axis>

                    <flux:chart.axis axis="y" tick-suffix="h" :format="['maximumFractionDigits' => 1]">
                        <flux:chart.axis.grid />
                        <flux:chart.axis.tick />
                    </flux:chart.axis>

                    <flux:chart.cursor type="area" />
                </flux:chart.svg>
            </flux:chart.viewport>

            <flux:chart.tooltip>
                <flux:chart.tooltip.heading field="date" :format="['weekday' => 'short', 'month' => 'short', 'day' => 'numeric']" />
                <flux:chart.tooltip.value field="billable" :label="__('Billable')" suffix="h" :format="['maximumFractionDigits' => 2]" />
                <flux:chart.tooltip.value field="non_billable" :label="__('Non-billable')" suffix="h" :format="['maximumFractionDigits' => 2]" />
            </flux:chart.tooltip>

            <div class="flex justify-center gap-4 pt-4">
                <flux:chart.legend :label="__('Billable')">
                    <flux:chart.legend.indicator class="bg-sky-500 dark:bg-sky-400" />
                </flux:chart.legend>

                <flux:chart.legend :label="__('Non-billable')">
                    <flux:chart.legend.indicator class="bg-zinc-300 dark:bg-zinc-500" />
                </flux:chart.legend>
            </div>
        </flux:chart>
    </section>

    <section class="space-y-4" data-test="report-groups">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <flux:heading size="lg" level="2">{{ __('Totals') }}</flux:heading>

            <flux:radio.group wire:model.live="groupBy" variant="segmented" size="sm" :aria-label="__('Group by')">
                <flux:radio value="project" :label="__('Project → Task')" />
                <flux:radio value="person" :label="__('Person')" />
                <flux:radio value="company" :label="__('Company')" />
            </flux:radio.group>
        </div>

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ match ($groupBy) { 'person' => __('Person'), 'company' => __('Company'), default => __('Project / task') } }}</flux:table.column>
                <flux:table.column align="end">{{ __('Entries') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Billable') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Hours') }}</flux:table.column>
                <flux:table.column align="end">{{ __('h:mm') }}</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @if ($groupBy === 'person')
                    @forelse ($this->groups as $row)
                        <flux:table.row :key="'person-'.$row['user']->id">
                            <flux:table.cell><x-user-chip :user="$row['user']" :viewer="$viewer" /></flux:table.cell>
                            <flux:table.cell align="end" class="tabular-nums">{{ $row['entries'] }}</flux:table.cell>
                            <flux:table.cell align="end" class="tabular-nums">{{ Duration::hours($row['billable_minutes']) }}</flux:table.cell>
                            <flux:table.cell align="end" variant="strong" class="tabular-nums">{{ Duration::hours($row['minutes']) }}</flux:table.cell>
                            <flux:table.cell align="end" class="tabular-nums">{{ Duration::clock($row['minutes']) }}</flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="5">{{ __('No time logged for these filters.') }}</flux:table.cell>
                        </flux:table.row>
                    @endforelse
                @elseif ($groupBy === 'company')
                    @forelse ($this->groups as $row)
                        <flux:table.row :key="'company-'.$row['company']->id">
                            <flux:table.cell variant="strong">{{ $row['company']->name }}</flux:table.cell>
                            <flux:table.cell align="end" class="tabular-nums">{{ $row['entries'] }}</flux:table.cell>
                            <flux:table.cell align="end" class="tabular-nums">{{ Duration::hours($row['billable_minutes']) }}</flux:table.cell>
                            <flux:table.cell align="end" variant="strong" class="tabular-nums">{{ Duration::hours($row['minutes']) }}</flux:table.cell>
                            <flux:table.cell align="end" class="tabular-nums">{{ Duration::clock($row['minutes']) }}</flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="5">{{ __('No time logged for these filters.') }}</flux:table.cell>
                        </flux:table.row>
                    @endforelse
                @else
                    @forelse ($this->groups as $group)
                        <flux:table.row :key="'project-'.$group['project']->id" class="bg-zinc-50 dark:bg-white/5">
                            <flux:table.cell variant="strong">
                                {{ $group['project']->name }}
                                <span class="ms-1 font-normal text-zinc-500 dark:text-zinc-400">{{ $group['project']->company->name }}</span>
                            </flux:table.cell>
                            <flux:table.cell align="end" class="tabular-nums">{{ $group['entries'] }}</flux:table.cell>
                            <flux:table.cell align="end" class="tabular-nums">{{ Duration::hours($group['billable_minutes']) }}</flux:table.cell>
                            <flux:table.cell align="end" variant="strong" class="tabular-nums">{{ Duration::hours($group['minutes']) }}</flux:table.cell>
                            <flux:table.cell align="end" class="tabular-nums">{{ Duration::clock($group['minutes']) }}</flux:table.cell>
                        </flux:table.row>

                        @foreach ($group['tasks'] as $row)
                            <flux:table.row :key="'task-'.$row['task']->id">
                                <flux:table.cell class="ps-6!">
                                    <a href="{{ route('projects.tasks.show', [$group['project'], $row['task']]) }}" wire:navigate class="hover:underline">{{ $row['task']->title }}</a>
                                </flux:table.cell>
                                <flux:table.cell align="end" class="tabular-nums">{{ $row['entries'] }}</flux:table.cell>
                                <flux:table.cell align="end" class="tabular-nums">{{ Duration::hours($row['billable_minutes']) }}</flux:table.cell>
                                <flux:table.cell align="end" class="tabular-nums">{{ Duration::hours($row['minutes']) }}</flux:table.cell>
                                <flux:table.cell align="end" class="tabular-nums">{{ Duration::clock($row['minutes']) }}</flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="5">{{ __('No time logged for these filters.') }}</flux:table.cell>
                        </flux:table.row>
                    @endforelse
                @endif
            </flux:table.rows>
        </flux:table>
    </section>

    <section class="space-y-4" data-test="report-entries">
        <flux:heading size="lg" level="2">{{ __('Entries') }}</flux:heading>

        <flux:table :paginate="$this->entries" pagination:scroll-to="[data-test=report-entries]">
            <flux:table.columns>
                <flux:table.column>{{ __('Date') }}</flux:table.column>
                <flux:table.column>{{ __('Person') }}</flux:table.column>
                <flux:table.column>{{ __('Task') }}</flux:table.column>
                <flux:table.column>{{ __('Description') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Hours') }}</flux:table.column>
                <flux:table.column>{{ __('Billable') }}</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->entries as $entry)
                    <flux:table.row :key="'entry-'.$entry->id">
                        <flux:table.cell class="whitespace-nowrap tabular-nums">{{ $entry->spent_on->format('M j') }}</flux:table.cell>
                        <flux:table.cell><x-user-chip :user="$entry->user" :viewer="$viewer" /></flux:table.cell>
                        <flux:table.cell class="max-w-72">
                            <a href="{{ route('projects.tasks.show', [$entry->project, $entry->task]) }}" wire:navigate class="block truncate font-medium text-zinc-800 hover:underline dark:text-white">{{ $entry->task->title }}</a>
                            <span class="block truncate text-xs text-zinc-500 dark:text-zinc-400">{{ $entry->project->company->name }} · {{ $entry->project->name }} · {{ $entry->task->taskList->name }}</span>
                        </flux:table.cell>
                        <flux:table.cell class="max-w-80 truncate">{{ $entry->description }}</flux:table.cell>
                        <flux:table.cell align="end" class="tabular-nums">{{ Duration::hours($entry->minutes) }}</flux:table.cell>
                        <flux:table.cell>
                            @if ($entry->billable)
                                <flux:badge size="sm" color="sky">{{ __('Billable') }}</flux:badge>
                            @else
                                <flux:badge size="sm" color="zinc">{{ __('Non-billable') }}</flux:badge>
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="6">{{ __('No time logged for these filters.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </section>
</div>
