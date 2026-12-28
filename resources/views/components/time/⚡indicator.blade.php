<?php

use App\Actions\Time\StopTimer;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\Timer;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/*
 * The running-timer indicator in the top bar, persisted across wire:navigate (@persist('timer') in the layout). Time
 * does not exist for clients, so it renders nothing for them.
 *
 * Idle, it is a clock icon linking to the viewer's time. While the viewer's own timer runs, it is a pill with the
 * task (a data-task-link, so the flyout opens it in place on that project's page), the elapsed time ticking in the
 * browser, and a Stop button.
 *
 * It holds no state: every render looks up the signed-in user's timer, so a persisted indicator never shows a timer
 * that isn't theirs. It re-syncs on timer-changed and when the browser tab becomes visible again; when the timer was
 * started or stopped in another tab meanwhile, it dispatches timer-changed so the flyout and the time page catch up.
 * Stopping dispatches timer-changed, time-logged {taskId} and timer-stopped {entryId}. The nested time.stopped-timer
 * modal answers timer-stopped from either Stop button, here or in the task flyout, so the viewer can describe the work.
 */
new class extends Component
{
    #[On('timer-changed')]
    public function refreshTimer(): void
    {
        unset($this->timer, $this->timerTask);
    }

    /**
     * Re-sync when the browser tab becomes visible again, telling the other time components when the timer changed
     * since this tab last showed it (the id it showed, or null for none).
     */
    public function resync(?int $shownTimerId): void
    {
        unset($this->timer, $this->timerTask);

        if ($this->timer?->id !== $shownTimerId) {
            $this->dispatch('timer-changed');
        }
    }

    #[Computed]
    public function canTrackTime(): bool
    {
        return Gate::allows('viewAny', TimeEntry::class);
    }

    /**
     * The signed-in user's running timer.
     */
    #[Computed]
    public function timer(): ?Timer
    {
        return Timer::query()->whereBelongsTo($this->viewer())->first();
    }

    /**
     * The timer's task, when the viewer can still see it.
     */
    #[Computed]
    public function timerTask(): ?Task
    {
        if ($this->timer === null) {
            return null;
        }

        return Task::query()->visibleTo($this->viewer())->with('project')->whereKey($this->timer->task_id)->first();
    }

    public function stop(StopTimer $stopTimer): void
    {
        $entry = $stopTimer->handle($this->viewer());

        unset($this->timer, $this->timerTask);
        $this->dispatch('timer-changed');

        if ($entry !== null) {
            $this->dispatch('time-logged', taskId: $entry->task_id);
            $this->dispatch('timer-stopped', entryId: $entry->id);
        }
    }

    private function viewer(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
};
?>

<div
    @if ($this->canTrackTime)
        data-timer-id="{{ $this->timer?->id }}"
        x-on:visibilitychange.document="document.visibilityState === 'visible' && $wire.resync($el.dataset.timerId ? Number($el.dataset.timerId) : null)"
    @endif
>
    @if ($this->canTrackTime)
        @php
            $timer = $this->timer;
            $task = $this->timerTask;
        @endphp

        @if ($timer === null)
            <flux:tooltip :content="__('Time')" position="bottom">
                <flux:button variant="ghost" size="sm" square icon="clock" :href="route('time.index')" wire:navigate :aria-label="__('Time')" data-test="timer-indicator" />
            </flux:tooltip>
        @else
            <flux:tooltip :content="__('Timers stop automatically after 12 hours.')" position="bottom">
                <div
                    class="flex max-w-72 items-center gap-2 rounded-full border border-zinc-200 bg-white py-0.5 ps-3 pe-0.5 text-sm shadow-xs dark:border-zinc-600 dark:bg-zinc-700"
                    data-test="timer-indicator"
                    data-running
                    wire:key="timer-indicator-{{ $timer->id }}"
                >
                    <span class="relative flex size-2 shrink-0" aria-hidden="true">
                        <span class="absolute inline-flex size-full animate-ping rounded-full bg-red-400 opacity-75 motion-reduce:hidden"></span>
                        <span class="relative inline-flex size-2 rounded-full bg-red-500"></span>
                    </span>

                    @if ($task !== null)
                        <a
                            href="{{ route('projects.tasks.show', [$task->project, $task]) }}"
                            data-task-link="{{ $task->id }}"
                            class="hidden min-w-0 truncate font-medium text-zinc-800 hover:underline sm:block dark:text-white"
                            title="{{ $task->title }}"
                        >{{ $task->title }}</a>
                    @else
                        <span class="hidden min-w-0 truncate font-medium text-zinc-800 sm:block dark:text-white">{{ __('Timer running') }}</span>
                    @endif

                    <x-time.elapsed :started-at="$timer->started_at" class="shrink-0 text-zinc-500 dark:text-zinc-300" wire:key="timer-indicator-elapsed-{{ $timer->id }}" />

                    <flux:button size="xs" variant="ghost" icon="stop" wire:click="stop" class="shrink-0 rounded-full!" :aria-label="__('Stop timer')" data-test="indicator-stop-timer">{{ __('Stop') }}</flux:button>
                </div>
            </flux:tooltip>
        @endif

        <livewire:time.stopped-timer wire:key="stopped-timer" />
    @endif
</div>
