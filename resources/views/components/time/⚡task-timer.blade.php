<?php

use App\Actions\Time\DeleteTimeEntry;
use App\Actions\Time\Duration;
use App\Actions\Time\LogTime;
use App\Actions\Time\StartTimer;
use App\Actions\Time\StopTimer;
use App\Actions\Time\UpdateTimeEntry;
use App\Actions\Time\UserTime;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\Timer;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/*
 * Start/stop timer and manual time logging for a task, in the task flyout. Time does not exist for clients, so it
 * renders nothing for them (and every action refuses them with a 404).
 *
 * Admins see every entry on the task and its total; subcontractors see only their own entries and their own total
 * (TaskPolicy::viewTime). When the total the viewer sees runs over the task's estimate, the overage shows under it;
 * a subcontractor's overage is measured on their own time, so it never reveals anyone else's. The elapsed time ticks
 * in the browser from the timer's start; the server is only asked when the timer starts or stops.
 *
 * Dispatches timer-changed after a start or stop, and time-logged {taskId} after an entry is logged, edited or
 * deleted. Stopping also dispatches timer-stopped {entryId}, which opens the time.stopped-timer modal. Listens for
 * timer-changed, so a timer stopped from the top bar shows here, for time-logged, so an entry described in that modal
 * shows here, and for task-updated, so a changed estimate shows here.
 */
new class extends Component
{
    private const int LISTED_ENTRIES = 50;

    public Task $task;

    public string $timerDescription = '';

    public string $logDate = '';

    public string $logHours = '';

    public string $logMinutes = '';

    public string $logDescription = '';

    public bool $logBillable = true;

    #[Locked]
    public ?int $editingEntryId = null;

    #[Locked]
    public ?int $deletingEntryId = null;

    public function mount(Task $task): void
    {
        $this->task = $task;
    }

    #[On('timer-changed')]
    public function refreshTimer(): void
    {
        unset($this->runningTimer);
    }

    /**
     * An entry on this task changed elsewhere (described in the time.stopped-timer modal, perhaps): re-render the list.
     */
    #[On('time-logged')]
    public function refreshEntries(?int $taskId = null): void
    {
        if ($taskId !== $this->task->getKey()) {
            $this->skipRender();
        }
    }

    /**
     * The flyout's fields changed this task (its estimate, perhaps): re-render with the uncached computed properties.
     */
    #[On('task-updated')]
    public function refreshTask(?int $taskId = null): void
    {
        if ($taskId !== $this->task->getKey()) {
            $this->skipRender();
        }
    }

    /**
     * The task as the viewer may see it right now, or null once it is hidden from them or deleted.
     */
    #[Computed]
    public function current(): ?Task
    {
        return Task::query()->visibleTo($this->viewer())->whereKey($this->task->getKey())->first();
    }

    #[Computed]
    public function canTrackTime(): bool
    {
        return $this->current !== null && Gate::allows('trackTime', $this->current);
    }

    /**
     * Whether the viewer may see everyone's time on the task (admins), rather than only their own.
     */
    #[Computed]
    public function canViewTaskTime(): bool
    {
        return $this->current !== null && Gate::allows('viewTime', $this->current);
    }

    /**
     * The viewer's own running timer, on this task or any other.
     */
    #[Computed]
    public function runningTimer(): ?Timer
    {
        return Timer::query()->whereBelongsTo($this->viewer())->first();
    }

    #[Computed]
    public function isRunningHere(): bool
    {
        return $this->runningTimer !== null && $this->runningTimer->task_id === $this->task->getKey();
    }

    /**
     * The title of the other task the viewer's timer runs on, when they can still see it.
     */
    #[Computed]
    public function otherTimerTaskTitle(): ?string
    {
        $timer = $this->runningTimer;

        if ($timer === null || $this->isRunningHere) {
            return null;
        }

        $title = Task::query()->visibleTo($this->viewer())->whereKey($timer->task_id)->value('title');

        return is_string($title) ? $title : null;
    }

    /**
     * The latest entries on the task the viewer may see: all of them for admins, their own for subcontractors.
     *
     * @return Collection<int, TimeEntry>
     */
    #[Computed]
    public function entries(): Collection
    {
        return $this->visibleEntries()
            ->with('user')
            ->orderByDesc('spent_on')
            ->orderByDesc('id')
            ->limit(self::LISTED_ENTRIES)
            ->get();
    }

    #[Computed]
    public function entryCount(): int
    {
        return $this->visibleEntries()->count();
    }

    #[Computed]
    public function ownMinutes(): int
    {
        return (int) TimeEntry::query()->whereBelongsTo($this->viewer())->where('task_id', $this->task->getKey())->sum('minutes');
    }

    /**
     * Everyone's minutes on the task, only for viewers who may see them.
     */
    #[Computed]
    public function taskMinutes(): ?int
    {
        if (! $this->canViewTaskTime) {
            return null;
        }

        return (int) TimeEntry::query()->visibleTo($this->viewer())->where('task_id', $this->task->getKey())->sum('minutes');
    }

    /**
     * How many minutes the total the viewer sees (everyone's for admins, their own for subcontractors) runs over the
     * task's estimate, or null when there is no estimate or the total is within it.
     */
    #[Computed]
    public function overageMinutes(): ?int
    {
        $estimate = $this->current?->estimated_minutes;

        if ($estimate === null || $estimate <= 0) {
            return null;
        }

        $total = $this->taskMinutes ?? $this->ownMinutes;

        return $total > $estimate ? $total - $estimate : null;
    }

    #[Computed]
    public function today(): string
    {
        return UserTime::today($this->viewer());
    }

    /**
     * Start the timer here. When it is running on another task, ask first; confirming stops that timer (recording
     * its time) and starts this one.
     */
    public function start(StartTimer $startTimer, bool $confirmed = false): void
    {
        $task = $this->trackableTask();
        $running = Timer::query()->whereBelongsTo($this->viewer())->first();

        if ($running !== null && $running->task_id !== $task->id && ! $confirmed) {
            unset($this->runningTimer);
            $this->modal('task-timer-switch')->show();

            return;
        }

        try {
            $startTimer->handle($this->viewer(), $task, $this->timerDescription);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['timerDescription' => $exception->validator->errors()->all()]);
        }

        $this->reset('timerDescription');
        $this->modal('task-timer-switch')->close();
        unset($this->runningTimer);

        $this->dispatch('timer-changed');
    }

    public function stop(StopTimer $stopTimer): void
    {
        $entry = $stopTimer->handle($this->viewer());

        unset($this->runningTimer);
        $this->dispatch('timer-changed');

        if ($entry !== null) {
            $this->dispatch('time-logged', taskId: $entry->task_id);
            $this->dispatch('timer-stopped', entryId: $entry->id);
        }
    }

    public function openLog(): void
    {
        Gate::authorize('create', [TimeEntry::class, $this->trackableTask()]);

        $this->resetErrorBag();
        $this->reset('editingEntryId', 'logHours', 'logMinutes', 'logDescription');
        $this->logDate = $this->today;
        $this->logBillable = true;

        $this->modal('task-timer-log')->show();
    }

    public function editEntry(int $entryId): void
    {
        $entry = $this->findEntry($entryId);
        Gate::authorize('update', $entry);

        $duration = Duration::split($entry->minutes);

        $this->resetErrorBag();
        $this->editingEntryId = $entry->id;
        $this->logDate = $entry->spent_on->toDateString();
        $this->logHours = (string) $duration['hours'];
        $this->logMinutes = (string) $duration['minutes'];
        $this->logDescription = $entry->description ?? '';
        $this->logBillable = $entry->billable;

        $this->modal('task-timer-log')->show();
    }

    public function saveEntry(LogTime $logTime, UpdateTimeEntry $updateTimeEntry): void
    {
        $this->validate([
            'logDate' => ['required', 'date_format:Y-m-d'],
            'logHours' => ['nullable', 'integer', 'min:0', 'max:24'],
            'logMinutes' => ['nullable', 'integer', 'min:0', 'max:59'],
        ], attributes: [
            'logDate' => __('date'),
            'logHours' => __('hours'),
            'logMinutes' => __('minutes'),
        ]);

        $minutes = (int) $this->logHours * 60 + (int) $this->logMinutes;
        $editingEntry = $this->editingEntryId === null ? null : $this->findEntry($this->editingEntryId);

        try {
            $entry = $editingEntry === null
                ? $logTime->handle($this->viewer(), $this->trackableTask(), $this->logDate, $minutes, $this->logDescription, $this->logBillable)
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

        $this->reset('editingEntryId', 'logHours', 'logMinutes', 'logDescription');
        $this->modal('task-timer-log')->close();
        $this->dispatch('time-logged', taskId: $entry->task_id);

        Flux::toast(variant: 'success', text: $isNew
            ? __('Logged :duration.', ['duration' => Duration::clock($entry->minutes)])
            : __('Time entry updated.'));
    }

    public function confirmDelete(int $entryId): void
    {
        $entry = $this->findEntry($entryId);
        Gate::authorize('delete', $entry);

        $this->deletingEntryId = $entry->id;

        $this->modal('task-timer-delete')->show();
    }

    public function deleteEntry(DeleteTimeEntry $deleteTimeEntry): void
    {
        if ($this->deletingEntryId === null) {
            return;
        }

        $entry = $this->findEntry($this->deletingEntryId);
        $deleteTimeEntry->handle($this->viewer(), $entry);

        $this->deletingEntryId = null;
        $this->modal('task-timer-delete')->close();
        $this->dispatch('time-logged', taskId: $entry->task_id);

        Flux::toast(text: __('Time entry deleted.'));
    }

    /**
     * The task, re-queried through the viewer's visibility; the actions authorize tracking time on it.
     */
    private function trackableTask(): Task
    {
        return $this->current ?? abort(404);
    }

    /**
     * One of the task's entries the viewer may see; the actions authorize changing it.
     */
    private function findEntry(int $entryId): TimeEntry
    {
        abort_unless($this->canTrackTime, 404);

        return $this->visibleEntries()->findOrFail($entryId);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<TimeEntry>
     */
    private function visibleEntries(): \Illuminate\Database\Eloquent\Builder
    {
        return TimeEntry::query()->visibleTo($this->viewer())->where('task_id', $this->task->getKey());
    }

    private function viewer(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
};
?>

<div>
    @if ($this->canTrackTime)
        @php
            $viewer = auth()->user();
            $timer = $this->runningTimer;
            $entries = $this->entries;
        @endphp

        <section class="space-y-4" data-test="task-timer" data-flyout-section="time">
            <div class="flex items-center justify-between gap-2">
                <flux:heading size="lg" level="3">{{ __('Time') }}</flux:heading>

                <flux:button variant="ghost" size="sm" icon="plus" wire:click="openLog" data-test="open-log-time">{{ __('Log time') }}</flux:button>
            </div>

            @if ($this->isRunningHere)
                <div class="space-y-2 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700" data-test="task-timer-running">
                    <div class="flex items-center gap-3">
                        <span class="relative flex size-2.5 shrink-0" aria-hidden="true">
                            <span class="absolute inline-flex size-full animate-ping rounded-full bg-red-400 opacity-75 motion-reduce:hidden"></span>
                            <span class="relative inline-flex size-2.5 rounded-full bg-red-500"></span>
                        </span>

                        <x-time.elapsed :started-at="$timer->started_at" class="text-lg font-semibold text-zinc-800 dark:text-white" wire:key="task-timer-elapsed-{{ $timer->id }}" />

                        <flux:spacer />

                        <flux:button size="sm" icon="stop" wire:click="stop" data-test="stop-timer">{{ __('Stop') }}</flux:button>
                    </div>

                    @if ($timer->description)
                        <flux:text size="sm" class="break-words">{{ $timer->description }}</flux:text>
                    @endif
                </div>
            @else
                <form wire:submit="start" class="space-y-2">
                    <div class="flex items-start gap-2">
                        <flux:input size="sm" wire:model="timerDescription" :placeholder="__('What are you working on?')" :aria-label="__('Timer description')" maxlength="255" class="min-w-0 flex-1" />

                        <flux:button type="submit" size="sm" variant="primary" icon="play" data-test="start-timer">{{ __('Start') }}</flux:button>
                    </div>

                    <flux:error name="timerDescription" />
                </form>
            @endif

            <dl class="grid grid-cols-[minmax(0,1fr)_auto] gap-x-4 gap-y-1 text-sm" data-test="task-time-totals">
                <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Your time') }}</dt>
                <dd class="text-end font-medium tabular-nums text-zinc-800 dark:text-white" data-test="own-time-total">{{ Duration::clock($this->ownMinutes) }}</dd>

                @if ($this->taskMinutes !== null)
                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Task total') }}</dt>
                    <dd class="text-end font-medium tabular-nums text-zinc-800 dark:text-white" data-test="task-time-total">{{ Duration::clock($this->taskMinutes) }}</dd>
                @endif

                @if ($this->overageMinutes !== null)
                    <dt class="text-red-600 dark:text-red-400">{{ __('Overage') }}</dt>
                    <dd class="text-end font-medium tabular-nums text-red-600 dark:text-red-400" data-test="task-time-overage">{{ Duration::clock($this->overageMinutes) }}</dd>
                @endif
            </dl>

            @if ($entries->isNotEmpty())
                <ul class="divide-y divide-zinc-100 dark:divide-zinc-700" data-test="task-time-entries">
                    @foreach ($entries as $entry)
                        <li class="space-y-1 py-2" wire:key="task-time-entry-{{ $entry->id }}">
                            <div class="flex items-center gap-2 text-sm">
                                <span class="font-medium tabular-nums text-zinc-800 dark:text-white">{{ Duration::clock($entry->minutes) }}</span>

                                <span class="text-zinc-500 dark:text-zinc-400">{{ $entry->spent_on->format('M j, Y') }}</span>

                                @unless ($entry->billable)
                                    <flux:badge size="sm" color="zinc">{{ __('Non-billable') }}</flux:badge>
                                @endunless

                                <flux:spacer />

                                @can('update', $entry)
                                    <flux:button variant="ghost" size="xs" square icon="pencil-square" wire:click="editEntry({{ $entry->id }})" :aria-label="__('Edit entry')" />
                                @endcan

                                @can('delete', $entry)
                                    <flux:button variant="ghost" size="xs" square icon="trash" wire:click="confirmDelete({{ $entry->id }})" :aria-label="__('Delete entry')" />
                                @endcan
                            </div>

                            @if ($this->canViewTaskTime)
                                <x-user-chip :user="$entry->user" :viewer="$viewer" />
                            @endif

                            @if ($entry->description)
                                <flux:text size="sm" class="break-words">{{ $entry->description }}</flux:text>
                            @endif
                        </li>
                    @endforeach
                </ul>

                @if ($this->entryCount > $entries->count())
                    <flux:text size="sm">{{ __('Showing the latest :count entries.', ['count' => $entries->count()]) }}</flux:text>
                @endif
            @endif
        </section>

        <flux:modal name="task-timer-log" class="w-full md:w-96">
            <form wire:submit="saveEntry" class="space-y-6">
                <flux:heading size="lg">{{ $editingEntryId === null ? __('Log time') : __('Edit time entry') }}</flux:heading>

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

        <flux:modal name="task-timer-switch" class="md:w-96">
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Switch timer?') }}</flux:heading>

                    <flux:text class="mt-2">
                        @if ($this->otherTimerTaskTitle !== null)
                            {{ __('Stop timer on “:task” and start here?', ['task' => $this->otherTimerTaskTitle]) }}
                        @else
                            {{ __('Stop the timer on your other task and start here?') }}
                        @endif
                    </flux:text>
                </div>

                <div class="flex gap-2">
                    <flux:spacer />

                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="primary" wire:click="start(true)" data-test="confirm-switch-timer">{{ __('Switch timer') }}</flux:button>
                </div>
            </div>
        </flux:modal>

        <flux:modal name="task-timer-delete" class="md:w-96">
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
    @endif
</div>
