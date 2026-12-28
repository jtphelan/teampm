<?php

use App\Actions\Time\DeleteTimeEntry;
use App\Actions\Time\Duration;
use App\Actions\Time\LogTime;
use App\Actions\Time\UpdateTimeEntry;
use App\Actions\Time\UserTime;
use App\Models\Project;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
 * "My time" for admins and subcontractors: the viewer's own entries for one month, grouped by day. Time does not exist
 * for clients (404).
 *
 * Entries on tasks the viewer can no longer see keep their time but not the task's name or link. Logging, editing and
 * deleting go through LogTime, UpdateTimeEntry and DeleteTimeEntry. Refreshes on timer-changed and time-logged.
 * The CSV export (time.export) covers any dates and, like the page, only the viewer's own entries.
 */
new #[Title('Time')] class extends Component
{
    private const int TASK_OPTIONS = 50;

    #[Url(except: '')]
    public string $month = '';

    public string $taskSearch = '';

    public ?string $logTaskId = null;

    public string $logDate = '';

    public string $logHours = '';

    public string $logMinutes = '';

    public string $logDescription = '';

    public bool $logBillable = true;

    public string $exportFrom = '';

    public string $exportTo = '';

    #[Locked]
    public ?int $editingEntryId = null;

    #[Locked]
    public ?int $deletingEntryId = null;

    public function mount(): void
    {
        Gate::authorize('viewAny', TimeEntry::class);

        $this->normalizeMonth();
    }

    public function updatedMonth(): void
    {
        $this->normalizeMonth();
    }

    #[On('timer-changed')]
    #[On('time-logged')]
    public function refreshEntries(): void
    {
        unset($this->entries);
    }

    /**
     * The first day of the shown month.
     */
    #[Computed]
    public function monthStart(): CarbonImmutable
    {
        return UserTime::parseMonth($this->month)
            ?? UserTime::parseMonth(UserTime::currentMonth($this->viewer()))
            ?? now()->startOfMonth()->startOfDay();
    }

    #[Computed]
    public function currentMonth(): string
    {
        return UserTime::currentMonth($this->viewer());
    }

    /**
     * The viewer's own entries in the month, newest first.
     *
     * @return Collection<int, TimeEntry>
     */
    #[Computed]
    public function entries(): Collection
    {
        $viewer = $this->viewer();

        return TimeEntry::query()
            ->visibleTo($viewer)
            ->whereBelongsTo($viewer)
            ->whereHas('task')
            ->where('spent_on', '>=', $this->monthStart->toDateString())
            ->where('spent_on', '<', $this->monthStart->addMonthNoOverflow()->toDateString())
            ->with('task.project')
            ->orderByDesc('spent_on')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * The entries grouped by day, newest day first, with each day's total.
     *
     * @return list<array{date: \Carbon\CarbonInterface, minutes: int, entries: Collection<int, TimeEntry>}>
     */
    #[Computed]
    public function days(): array
    {
        return $this->entries
            ->groupBy(fn (TimeEntry $entry): string => $entry->spent_on->toDateString())
            ->map(fn (Collection $entries): array => [
                'date' => $entries->first()->spent_on,
                'minutes' => (int) $entries->sum('minutes'),
                'entries' => $entries,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{minutes: int, billable_minutes: int}
     */
    #[Computed]
    public function totals(): array
    {
        return [
            'minutes' => (int) $this->entries->sum('minutes'),
            'billable_minutes' => (int) $this->entries->where('billable', true)->sum('minutes'),
        ];
    }

    /**
     * The ids of the listed entries' tasks that the viewer can still see.
     *
     * @return array<int, true>
     */
    #[Computed]
    public function visibleTaskIds(): array
    {
        return Task::query()
            ->visibleTo($this->viewer())
            ->whereIn('id', $this->entries->pluck('task_id')->unique()->all())
            ->pluck('id')
            ->mapWithKeys(fn (mixed $id): array => [(int) $id => true])
            ->all();
    }

    /**
     * Tasks the viewer may log time on (Task::visibleTo matches TaskPolicy::view, and clients never get here), in active
     * projects, matching the search; grouped by project, by project name. LogTime authorizes the chosen task.
     *
     * @return \Illuminate\Support\Collection<int, Collection<int, Task>>
     */
    #[Computed]
    public function taskOptions(): \Illuminate\Support\Collection
    {
        $search = trim($this->taskSearch);

        $tasks = $this->trackableTasks()
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereContains('title', $search)
                ->orWhereHas('project', fn (Builder $project) => $project->whereContains('name', $search))))
            ->with('project')
            ->latest('updated_at')
            ->limit(self::TASK_OPTIONS)
            ->get();

        if ($this->logTaskId !== null && ! $tasks->contains('id', (int) $this->logTaskId)) {
            $selected = $this->trackableTasks()->with('project')->find((int) $this->logTaskId);

            if ($selected !== null) {
                $tasks->prepend($selected);
            }
        }

        return $tasks
            ->sortBy(fn (Task $task): string => mb_strtolower($task->project->name.' '.$task->title))
            ->groupBy('project_id');
    }

    #[Computed]
    public function editingEntry(): ?TimeEntry
    {
        return $this->editingEntryId === null ? null : $this->ownEntries()->with('task')->find($this->editingEntryId);
    }

    #[Computed]
    public function today(): string
    {
        return UserTime::today($this->viewer());
    }

    public function showMonth(string $month): void
    {
        $this->month = $month;
        $this->normalizeMonth();
    }

    public function openLog(): void
    {
        $this->resetErrorBag();
        $this->reset('editingEntryId', 'logTaskId', 'taskSearch', 'logHours', 'logMinutes', 'logDescription');
        $this->logDate = $this->today;
        $this->logBillable = true;

        $this->modal('log-time')->show();
    }

    /**
     * Ask for the dates to export, starting at the shown month (up to today).
     */
    public function openExport(): void
    {
        $this->resetErrorBag();
        $this->exportFrom = $this->monthStart->toDateString();
        $this->exportTo = min($this->monthStart->endOfMonth()->toDateString(), $this->today);

        $this->modal('export-time')->show();
    }

    public function export(): void
    {
        $this->validate([
            'exportFrom' => ['required', 'date_format:Y-m-d'],
            'exportTo' => ['required', 'date_format:Y-m-d', 'after_or_equal:exportFrom'],
        ], [
            'exportTo.after_or_equal' => __('The end date can’t be before the start date.'),
        ], [
            'exportFrom' => __('start date'),
            'exportTo' => __('end date'),
        ]);

        $this->modal('export-time')->close();
        $this->redirectRoute('time.export', ['from' => $this->exportFrom, 'to' => $this->exportTo]);
    }

    public function editEntry(int $entryId): void
    {
        $entry = $this->ownEntries()->findOrFail($entryId);
        Gate::authorize('update', $entry);

        $duration = Duration::split($entry->minutes);

        $this->resetErrorBag();
        $this->editingEntryId = $entry->id;
        $this->logTaskId = null;
        $this->logDate = $entry->spent_on->toDateString();
        $this->logHours = (string) $duration['hours'];
        $this->logMinutes = (string) $duration['minutes'];
        $this->logDescription = $entry->description ?? '';
        $this->logBillable = $entry->billable;

        $this->modal('log-time')->show();
    }

    public function saveEntry(LogTime $logTime, UpdateTimeEntry $updateTimeEntry): void
    {
        $this->validate([
            'logTaskId' => $this->editingEntryId === null ? ['required'] : ['nullable'],
            'logDate' => ['required', 'date_format:Y-m-d'],
            'logHours' => ['nullable', 'integer', 'min:0', 'max:24'],
            'logMinutes' => ['nullable', 'integer', 'min:0', 'max:59'],
        ], [
            'logTaskId.required' => __('Choose a task.'),
        ], [
            'logDate' => __('date'),
            'logHours' => __('hours'),
            'logMinutes' => __('minutes'),
        ]);

        $minutes = (int) $this->logHours * 60 + (int) $this->logMinutes;
        $task = $this->editingEntryId === null ? $this->chosenTask() : null;
        $editingEntry = $this->editingEntryId === null ? null : $this->ownEntries()->findOrFail($this->editingEntryId);

        try {
            $entry = $editingEntry === null
                ? $logTime->handle($this->viewer(), $task, $this->logDate, $minutes, $this->logDescription, $this->logBillable)
                : $updateTimeEntry->handle($this->viewer(), $editingEntry, $this->logDate, $minutes, $this->logDescription, $this->logBillable);
        } catch (ValidationException $exception) {
            $errors = $exception->validator->errors();

            throw ValidationException::withMessages(array_filter([
                'logDate' => $errors->get('spent_on'),
                'logDuration' => $errors->get('minutes'),
                'logDescription' => $errors->get('description'),
            ]));
        }

        $isNew = $this->editingEntryId === null;

        $this->reset('editingEntryId', 'logTaskId', 'taskSearch', 'logHours', 'logMinutes', 'logDescription');
        $this->modal('log-time')->close();
        $this->month = $entry->spent_on->format('Y-m');
        $this->normalizeMonth();
        $this->dispatch('time-logged', taskId: $entry->task_id);

        Flux::toast(variant: 'success', text: $isNew
            ? __('Logged :duration.', ['duration' => Duration::clock($entry->minutes)])
            : __('Time entry updated.'));
    }

    public function confirmDelete(int $entryId): void
    {
        $entry = $this->ownEntries()->findOrFail($entryId);
        Gate::authorize('delete', $entry);

        $this->deletingEntryId = $entry->id;

        $this->modal('delete-time-entry')->show();
    }

    public function deleteEntry(DeleteTimeEntry $deleteTimeEntry): void
    {
        if ($this->deletingEntryId === null) {
            return;
        }

        $entry = $this->ownEntries()->findOrFail($this->deletingEntryId);
        $deleteTimeEntry->handle($this->viewer(), $entry);

        $this->deletingEntryId = null;
        $this->modal('delete-time-entry')->close();
        unset($this->entries);
        $this->dispatch('time-logged', taskId: $entry->task_id);

        Flux::toast(text: __('Time entry deleted.'));
    }

    /**
     * The chosen task, re-queried through the viewer's visibility; LogTime authorizes tracking time on it.
     *
     * @throws ValidationException when no visible task is chosen
     */
    private function chosenTask(): Task
    {
        $task = $this->logTaskId === null || ! ctype_digit($this->logTaskId)
            ? null
            : $this->trackableTasks()->find((int) $this->logTaskId);

        return $task ?? throw ValidationException::withMessages(['logTaskId' => __('Choose a task.')]);
    }

    /**
     * @return Builder<Task>
     */
    private function trackableTasks(): Builder
    {
        return Task::query()
            ->visibleTo($this->viewer())
            ->whereIn('project_id', Project::query()->visibleTo($this->viewer())->whereNull('archived_at')->select('projects.id'));
    }

    /**
     * The viewer's own entries; the actions authorize changing them.
     *
     * @return Builder<TimeEntry>
     */
    private function ownEntries(): Builder
    {
        $viewer = $this->viewer();

        return TimeEntry::query()->visibleTo($viewer)->whereBelongsTo($viewer)->whereHas('task');
    }

    private function normalizeMonth(): void
    {
        if ($this->month !== '' && (UserTime::parseMonth($this->month) === null || $this->month === $this->currentMonth)) {
            $this->month = '';
        }

        unset($this->monthStart, $this->entries);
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
    $monthStart = $this->monthStart;
    $isCurrentMonth = $monthStart->format('Y-m') === $this->currentMonth;
    $totals = $this->totals;
    $visibleTaskIds = $this->visibleTaskIds;
@endphp

<div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <flux:heading size="xl" level="1">{{ __('My time') }}</flux:heading>

        <div class="flex flex-wrap items-center gap-2">
            <flux:button icon="arrow-down-tray" wire:click="openExport" data-test="open-export-time">{{ __('Export CSV') }}</flux:button>
            <flux:button variant="primary" icon="plus" wire:click="openLog" data-test="open-log-time">{{ __('Log time') }}</flux:button>
        </div>
    </div>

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

    <div class="grid gap-4 sm:grid-cols-2 lg:max-w-xl">
        <flux:card size="sm" class="space-y-1">
            <flux:text>{{ __('Month total') }}</flux:text>
            <flux:heading size="xl" class="tabular-nums" data-test="month-total">{{ Duration::clock($totals['minutes']) }}</flux:heading>
        </flux:card>

        <flux:card size="sm" class="space-y-1">
            <flux:text>{{ __('Billable') }}</flux:text>
            <flux:heading size="xl" class="tabular-nums" data-test="billable-total">{{ Duration::clock($totals['billable_minutes']) }}</flux:heading>
        </flux:card>
    </div>

    @forelse ($this->days as $day)
        <section class="space-y-2" wire:key="time-day-{{ $day['date']->toDateString() }}" data-test="time-day">
            <div class="flex items-baseline justify-between gap-4 border-b border-zinc-200 pb-2 dark:border-zinc-700">
                <flux:heading size="md" level="3">{{ $day['date']->format('l, F j') }}</flux:heading>
                <span class="text-sm font-medium tabular-nums text-zinc-800 dark:text-white" data-test="day-total">{{ Duration::clock($day['minutes']) }}</span>
            </div>

            <ul class="divide-y divide-zinc-100 dark:divide-zinc-700/50">
                @foreach ($day['entries'] as $entry)
                    <li class="flex items-start gap-4 py-2" wire:key="time-entry-{{ $entry->id }}">
                        <div class="min-w-0 flex-1 space-y-0.5">
                            @if (isset($visibleTaskIds[$entry->task_id]))
                                <div class="flex min-w-0 flex-wrap items-baseline gap-x-2 text-sm">
                                    <a href="{{ route('projects.tasks.show', [$entry->task->project, $entry->task]) }}" wire:navigate class="truncate font-medium text-zinc-800 hover:underline dark:text-white">{{ $entry->task->title }}</a>
                                    <span class="truncate text-zinc-500 dark:text-zinc-400">{{ $entry->task->project->name }}</span>
                                </div>
                            @else
                                <span class="text-sm font-medium text-zinc-500 dark:text-zinc-400">{{ __('Task no longer available') }}</span>
                            @endif

                            @if ($entry->description)
                                <flux:text size="sm" class="break-words">{{ $entry->description }}</flux:text>
                            @endif
                        </div>

                        <div class="flex shrink-0 items-center gap-2">
                            @unless ($entry->billable)
                                <flux:badge size="sm" color="zinc">{{ __('Non-billable') }}</flux:badge>
                            @endunless

                            <span class="w-12 text-end text-sm font-medium tabular-nums text-zinc-800 dark:text-white">{{ Duration::clock($entry->minutes) }}</span>

                            <flux:dropdown position="bottom" align="end">
                                <flux:button variant="ghost" size="xs" square icon="ellipsis-horizontal" :aria-label="__('Entry actions')" />

                                <flux:menu>
                                    <flux:menu.item icon="pencil-square" wire:click="editEntry({{ $entry->id }})">{{ __('Edit') }}</flux:menu.item>
                                    <flux:menu.item icon="trash" variant="danger" wire:click="confirmDelete({{ $entry->id }})">{{ __('Delete') }}</flux:menu.item>
                                </flux:menu>
                            </flux:dropdown>
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    @empty
        <flux:card class="text-center">
            <flux:text>{{ __('No time logged in :month.', ['month' => $monthStart->format('F Y')]) }}</flux:text>
        </flux:card>
    @endforelse

    <flux:modal name="log-time" class="w-full md:w-[28rem]">
        <form wire:submit="saveEntry" class="space-y-6">
            <flux:heading size="lg">{{ $editingEntryId === null ? __('Log time') : __('Edit time entry') }}</flux:heading>

            @if ($editingEntryId === null)
                <flux:select wire:model="logTaskId" variant="combobox" :filter="false" :label="__('Task')" data-test="log-time-task">
                    <x-slot name="input">
                        <flux:select.input wire:model.live.debounce.300ms="taskSearch" :placeholder="__('Search tasks…')" />
                    </x-slot>

                    @foreach ($this->taskOptions as $projectId => $tasks)
                        <flux:select.group :label="$tasks->first()->project->name" wire:key="task-group-{{ $projectId }}">
                            @foreach ($tasks as $task)
                                <flux:select.option :value="(string) $task->id" wire:key="task-option-{{ $task->id }}">{{ $task->title }}</flux:select.option>
                            @endforeach
                        </flux:select.group>
                    @endforeach

                    <x-slot name="empty">
                        <flux:select.option.empty>{{ __('No tasks found.') }}</flux:select.option.empty>
                    </x-slot>
                </flux:select>
            @else
                <flux:field>
                    <flux:label>{{ __('Task') }}</flux:label>

                    @php
                        $editingTask = $this->editingEntry?->task;
                    @endphp

                    <flux:text class="text-zinc-800! dark:text-white!">
                        {{ $editingTask !== null && isset($visibleTaskIds[$editingTask->id]) ? $editingTask->title : __('Task no longer available') }}
                    </flux:text>
                </flux:field>
            @endif

            <flux:date-picker wire:model="logDate" :max="$this->today" :label="__('Date')" />

            <flux:field>
                <flux:label>{{ __('Duration') }}</flux:label>
                <flux:description>{{ __('Whole hours (0–24) and minutes (0–59). For 1½ hours, enter 1 and 30.') }}</flux:description>

                <div class="grid grid-cols-2 gap-2">
                    <flux:input.group>
                        <flux:input type="number" min="0" max="24" inputmode="numeric" wire:model="logHours" placeholder="0" :aria-label="__('Hours')" />
                        <flux:input.group.suffix>{{ __('hours') }}</flux:input.group.suffix>
                    </flux:input.group>

                    <flux:input.group>
                        <flux:input type="number" min="0" max="59" inputmode="numeric" wire:model="logMinutes" placeholder="0" :aria-label="__('Minutes')" />
                        <flux:input.group.suffix>{{ __('minutes') }}</flux:input.group.suffix>
                    </flux:input.group>
                </div>

                <flux:error name="logHours" />
                <flux:error name="logMinutes" />
                <flux:error name="logDuration" />
            </flux:field>

            <flux:textarea wire:model="logDescription" :label="__('Description')" rows="2" />

            <flux:switch wire:model="logBillable" :label="__('Billable')" align="left" />

            <div class="flex gap-2">
                <flux:spacer />

                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button type="submit" variant="primary" data-test="save-time-entry">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="export-time" class="w-full md:w-[28rem]">
        <form wire:submit="export" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Export your time') }}</flux:heading>
                <flux:text class="mt-2">{{ __('Downloads your own time entries for these dates as a CSV file.') }}</flux:text>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:date-picker wire:model="exportFrom" :max="$this->today" :label="__('From')" />
                <flux:date-picker wire:model="exportTo" :max="$this->today" :label="__('To')" />
            </div>

            <div class="flex gap-2">
                <flux:spacer />

                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button type="submit" variant="primary" icon="arrow-down-tray" data-test="export-time">{{ __('Export CSV') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="delete-time-entry" class="md:w-96">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Delete this time entry?') }}</flux:heading>

                <flux:text class="mt-2">{{ __('The time is removed from every total and report.') }}</flux:text>
            </div>

            <div class="flex gap-2">
                <flux:spacer />

                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="danger" wire:click="deleteEntry" data-test="confirm-delete-time-entry">{{ __('Delete entry') }}</flux:button>
            </div>
        </div>
    </flux:modal>
</div>
