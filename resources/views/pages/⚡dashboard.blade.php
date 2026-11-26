<?php

use App\Actions\Dashboard\DueDateWindow;
use App\Actions\Dashboard\MyTasks;
use App\Actions\Dashboard\NotifiedComments;
use App\Actions\Dashboard\ReviewQueues;
use App\Actions\Dashboard\StarredProjects;
use App\Actions\Dashboard\WeeklyTime;
use App\Actions\Time\UserTime;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Task;
use App\Models\Timer;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * The dashboard. Everyone gets their open assigned tasks (stat tiles and "Up next"), their latest comment
 * notifications and their starred projects. Admins also get the review queues (requests that still carry their
 * fail-closed hidden flag, and tasks in QA) and the team's time this week; subcontractors get their own time this
 * week and their running timer, read-only (the top-bar indicator stops it). Clients never see time.
 *
 * It holds no state: everything is viewer-dependent, so it lives in uncached computed properties that read through
 * the visibleTo scopes (see app/Actions/Dashboard). Re-renders on timer-changed and time-logged.
 */
new #[Title('Dashboard')] class extends Component
{
    /**
     * The most rows each list shows.
     */
    private const int LIST_LIMIT = 8;

    private const int STARRED_LIMIT = 6;

    #[On('timer-changed')]
    #[On('time-logged')]
    public function refreshTime(): void
    {
        unset($this->ownTime, $this->teamTime, $this->timer, $this->timerTask);
    }

    #[Computed]
    public function window(): DueDateWindow
    {
        return DueDateWindow::for($this->viewer());
    }

    #[Computed]
    public function greeting(): string
    {
        $hour = UserTime::now($this->viewer())->hour;

        return match (true) {
            $hour < 12 => __('Good morning'),
            $hour < 18 => __('Good afternoon'),
            default => __('Good evening'),
        };
    }

    #[Computed]
    public function isAdmin(): bool
    {
        return $this->viewer()->isAdmin();
    }

    /**
     * @return array{open: int, overdue: int, due_this_week: int}
     */
    #[Computed]
    public function stats(): array
    {
        return app(MyTasks::class)->stats($this->viewer(), $this->window);
    }

    /**
     * The viewer's open assigned tasks, soonest due first.
     *
     * @return Collection<int, Task>
     */
    #[Computed]
    public function upNext(): Collection
    {
        $myTasks = app(MyTasks::class);

        $tasks = $myTasks->orderByDueDate($myTasks->openAssigned($this->viewer()))
            ->limit(self::LIST_LIMIT)
            ->get();

        return $myTasks->loadForRows($tasks, $this->viewer());
    }

    /**
     * @return Collection<int, Comment>
     */
    #[Computed]
    public function notifications(): Collection
    {
        return app(NotifiedComments::class)->latest($this->viewer(), self::LIST_LIMIT);
    }

    /**
     * @return Collection<int, Project>
     */
    #[Computed]
    public function starredProjects(): Collection
    {
        return app(StarredProjects::class)->latest($this->viewer(), self::STARRED_LIMIT);
    }

    /**
     * Requests still hidden from the other side (admins only).
     *
     * @return Collection<int, Task>
     */
    #[Computed]
    public function triage(): Collection
    {
        if (! $this->isAdmin) {
            return new Collection;
        }

        return app(ReviewQueues::class)->needsTriage($this->viewer())
            ->with(['project', 'taskList', 'creator'])
            ->limit(self::LIST_LIMIT)
            ->get();
    }

    #[Computed]
    public function triageCount(): int
    {
        return $this->isAdmin ? app(ReviewQueues::class)->needsTriage($this->viewer())->count() : 0;
    }

    /**
     * Tasks waiting in QA (admins only).
     *
     * @return Collection<int, Task>
     */
    #[Computed]
    public function inQualityAssurance(): Collection
    {
        if (! $this->isAdmin) {
            return new Collection;
        }

        $tasks = app(ReviewQueues::class)->inQualityAssurance($this->viewer())
            ->limit(self::LIST_LIMIT)
            ->get();

        return app(MyTasks::class)->loadForRows($tasks, $this->viewer());
    }

    #[Computed]
    public function inQualityAssuranceCount(): int
    {
        return $this->isAdmin ? app(ReviewQueues::class)->inQualityAssurance($this->viewer())->count() : 0;
    }

    /**
     * Everyone's time this week, for viewers who may see time reports (admins).
     *
     * @return array{minutes: int, billable_minutes: int}|null
     */
    #[Computed]
    public function teamTime(): ?array
    {
        return app(WeeklyTime::class)->forTeam($this->viewer(), $this->window);
    }

    /**
     * The viewer's own time this week, for viewers who track time but don't see reports (subcontractors).
     *
     * @return array{minutes: int, billable_minutes: int}|null
     */
    #[Computed]
    public function ownTime(): ?array
    {
        return $this->teamTime === null ? app(WeeklyTime::class)->forViewer($this->viewer(), $this->window) : null;
    }

    /**
     * The viewer's running timer, shown alongside their own time.
     */
    #[Computed]
    public function timer(): ?Timer
    {
        return $this->ownTime === null ? null : Timer::query()->whereBelongsTo($this->viewer())->first();
    }

    /**
     * The running timer's task, when the viewer can still see it.
     */
    #[Computed]
    public function timerTask(): ?Task
    {
        if ($this->timer === null) {
            return null;
        }

        return Task::query()->visibleTo($this->viewer())->with('project')->whereKey($this->timer->task_id)->first();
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
    $viewer = auth()->user();
    $window = $this->window;
    $stats = $this->stats;
    $weekRange = $window->weekStart()->format('M j').' – '.$window->weekEnd()->format('M j');
@endphp

<div class="space-y-6">
    <div>
        <flux:heading size="xl" level="1">{{ $this->greeting }}, {{ Illuminate\Support\Str::of($viewer->name)->trim()->before(' ') }}</flux:heading>
        <flux:text class="mt-1">{{ $window->today->format('l, F j') }}</flux:text>
    </div>

    <div class="grid gap-4 sm:grid-cols-3" data-test="dashboard-stats">
        <x-dashboard.stat :label="__('My open tasks')" :value="$stats['open']" icon="clipboard-document-list" :href="route('my-work')" data-test="stat-open" />
        <x-dashboard.stat :label="__('Overdue')" :value="$stats['overdue']" icon="exclamation-triangle" :href="route('my-work')" alert data-test="stat-overdue" />
        <x-dashboard.stat :label="__('Due this week')" :value="$stats['due_this_week']" icon="calendar-days" :href="route('my-work')" data-test="stat-due-this-week" />
    </div>

    <div class="grid items-start gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <flux:card data-test="up-next">
                <flux:card.header>
                    <flux:card.heading size="lg" level="2">{{ __('Up next') }}</flux:card.heading>
                    <flux:card.subheading>{{ __('Your open tasks, soonest due first') }}</flux:card.subheading>

                    <flux:card.actions>
                        <flux:button size="sm" variant="ghost" icon:trailing="arrow-right" :href="route('my-work')" wire:navigate>{{ __('My Work') }}</flux:button>
                    </flux:card.actions>
                </flux:card.header>

                <flux:card.body>
                    @if ($this->upNext->isEmpty())
                        <x-dashboard.empty icon="check-circle">{{ __('Nothing assigned to you right now.') }}</x-dashboard.empty>
                    @else
                        <div class="-mx-2 divide-y divide-zinc-100 dark:divide-white/5">
                            @foreach ($this->upNext as $task)
                                <x-dashboard.task-row :task="$task" :viewer="$viewer" :window="$window" :show-assignees="false" wire:key="up-next-{{ $task->id }}" />
                            @endforeach
                        </div>
                    @endif
                </flux:card.body>
            </flux:card>

            @if ($this->isAdmin)
                <flux:card data-test="needs-triage">
                    <flux:card.header>
                        <flux:card.heading size="lg" level="2" class="flex items-center gap-2">
                            {{ __('Needs triage') }}
                            <flux:badge size="sm" :color="$this->triageCount > 0 ? 'amber' : 'zinc'" data-test="triage-count">{{ $this->triageCount }}</flux:badge>
                        </flux:card.heading>
                        <flux:card.subheading>{{ __('Requests from the last 30 days that the other side can’t see yet') }}</flux:card.subheading>
                    </flux:card.header>

                    <flux:card.body>
                        @if ($this->triage->isEmpty())
                            <x-dashboard.empty icon="inbox">{{ __('No requests waiting for review.') }}</x-dashboard.empty>
                        @else
                            <div class="-mx-2 divide-y divide-zinc-100 dark:divide-white/5">
                                @foreach ($this->triage as $task)
                                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5 px-2 py-2.5 hover:bg-zinc-50 dark:hover:bg-white/[0.03]" data-task-row="{{ $task->id }}" wire:key="triage-{{ $task->id }}">
                                        <div class="min-w-0 flex-1 basis-56">
                                            <a href="{{ route('projects.tasks.show', [$task->project, $task]) }}" wire:navigate class="block truncate text-sm font-medium text-zinc-800 hover:underline dark:text-white">{{ $task->title }}</a>

                                            <p class="truncate text-xs text-zinc-500 dark:text-zinc-400">
                                                {{ $task->project->name }}
                                                <span aria-hidden="true">›</span><span class="sr-only">,</span>
                                                {{ $task->taskList->name }}
                                            </p>
                                        </div>

                                        <div class="flex flex-wrap items-center gap-2">
                                            <x-user-chip :user="$task->creator" :viewer="$viewer" />
                                            <x-projects.hidden-flags :record="$task" />
                                            <time datetime="{{ $task->created_at?->toIso8601String() }}" class="text-xs text-zinc-500 dark:text-zinc-400">{{ $task->created_at?->diffForHumans(short: true) }}</time>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </flux:card.body>
                </flux:card>

                <flux:card data-test="in-qa">
                    <flux:card.header>
                        <flux:card.heading size="lg" level="2" class="flex items-center gap-2">
                            {{ __('In QA') }}
                            <flux:badge size="sm" data-test="qa-count">{{ $this->inQualityAssuranceCount }}</flux:badge>
                        </flux:card.heading>
                        <flux:card.subheading>{{ __('Waiting for review, most recently updated first') }}</flux:card.subheading>
                    </flux:card.header>

                    <flux:card.body>
                        @if ($this->inQualityAssurance->isEmpty())
                            <x-dashboard.empty icon="check-badge">{{ __('Nothing is waiting in QA.') }}</x-dashboard.empty>
                        @else
                            <div class="-mx-2 divide-y divide-zinc-100 dark:divide-white/5">
                                @foreach ($this->inQualityAssurance as $task)
                                    <x-dashboard.task-row :task="$task" :viewer="$viewer" :window="$window" wire:key="qa-{{ $task->id }}" />
                                @endforeach
                            </div>
                        @endif
                    </flux:card.body>
                </flux:card>
            @endif

            <section class="space-y-3" data-test="starred-projects">
                <flux:card.header size="sm">
                    <flux:card.heading size="lg" level="2">{{ __('Starred projects') }}</flux:card.heading>

                    <flux:card.actions>
                        <flux:button size="sm" variant="ghost" icon:trailing="arrow-right" :href="route('projects.index')" wire:navigate>{{ __('All projects') }}</flux:button>
                    </flux:card.actions>
                </flux:card.header>

                @if ($this->starredProjects->isEmpty())
                    <div class="rounded-xl border border-dashed border-zinc-300 dark:border-zinc-600">
                        <x-dashboard.empty icon="star">{{ __('Star a project to keep it here.') }}</x-dashboard.empty>
                    </div>
                @else
                    <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        @foreach ($this->starredProjects as $project)
                            <x-dashboard.project-card :project="$project" wire:key="starred-project-{{ $project->id }}" />
                        @endforeach
                    </div>
                @endif
            </section>
        </div>

        <div class="space-y-6">
            @if ($this->teamTime !== null)
                <flux:card data-test="team-time">
                    <flux:card.header>
                        <flux:card.heading size="lg" level="2">{{ __('Time this week') }}</flux:card.heading>
                        <flux:card.subheading>{{ __('Everyone, :range', ['range' => $weekRange]) }}</flux:card.subheading>

                        <flux:card.actions>
                            <flux:button size="sm" variant="ghost" icon:trailing="arrow-right" :href="route('reports.time')" wire:navigate>{{ __('Report') }}</flux:button>
                        </flux:card.actions>
                    </flux:card.header>

                    <flux:card.body>
                        <dl class="grid grid-cols-2 gap-4">
                            <div>
                                <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Total') }}</dt>
                                <dd class="text-2xl font-semibold text-zinc-800 tabular-nums dark:text-white" data-test="team-time-total">{{ App\Actions\Time\Duration::clock($this->teamTime['minutes']) }}</dd>
                            </div>

                            <div>
                                <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Billable') }}</dt>
                                <dd class="text-2xl font-semibold text-zinc-800 tabular-nums dark:text-white" data-test="team-time-billable">{{ App\Actions\Time\Duration::clock($this->teamTime['billable_minutes']) }}</dd>
                            </div>
                        </dl>
                    </flux:card.body>
                </flux:card>
            @endif

            @if ($this->ownTime !== null)
                @php
                    $timer = $this->timer;
                    $timerTask = $this->timerTask;
                @endphp

                <flux:card data-test="own-time">
                    <flux:card.header>
                        <flux:card.heading size="lg" level="2">{{ __('My time this week') }}</flux:card.heading>
                        <flux:card.subheading>{{ $weekRange }}</flux:card.subheading>

                        <flux:card.actions>
                            <flux:button size="sm" variant="ghost" icon:trailing="arrow-right" :href="route('time.index')" wire:navigate>{{ __('My time') }}</flux:button>
                        </flux:card.actions>
                    </flux:card.header>

                    <flux:card.body class="space-y-4">
                        <div class="text-2xl font-semibold text-zinc-800 tabular-nums dark:text-white" data-test="own-time-total">{{ App\Actions\Time\Duration::clock($this->ownTime['minutes']) }}</div>

                        <flux:separator variant="subtle" />

                        <div class="flex min-w-0 items-center gap-2 text-sm" data-test="timer-status">
                            @if ($timer !== null)
                                <span class="relative flex size-2 shrink-0" aria-hidden="true">
                                    <span class="absolute inline-flex size-full animate-ping rounded-full bg-red-400 opacity-75 motion-reduce:hidden"></span>
                                    <span class="relative inline-flex size-2 rounded-full bg-red-500"></span>
                                </span>

                                @if ($timerTask !== null)
                                    <a href="{{ route('projects.tasks.show', [$timerTask->project, $timerTask]) }}" wire:navigate class="min-w-0 truncate font-medium text-zinc-800 hover:underline dark:text-white">{{ $timerTask->title }}</a>
                                @else
                                    <span class="min-w-0 truncate font-medium text-zinc-800 dark:text-white">{{ __('Timer running') }}</span>
                                @endif

                                <x-time.elapsed :started-at="$timer->started_at" class="ms-auto shrink-0 text-zinc-500 dark:text-zinc-400" wire:key="dashboard-timer-{{ $timer->id }}" />
                            @else
                                <flux:icon.clock variant="micro" class="text-zinc-400" />
                                <flux:text size="sm">{{ __('No timer running.') }}</flux:text>
                            @endif
                        </div>
                    </flux:card.body>
                </flux:card>
            @endif

            <flux:card data-test="for-you">
                <flux:card.header>
                    <flux:card.heading size="lg" level="2">{{ __('For you') }}</flux:card.heading>
                    <flux:card.subheading>{{ __('Comments you were notified about') }}</flux:card.subheading>
                </flux:card.header>

                <flux:card.body>
                    @if ($this->notifications->isEmpty())
                        <x-dashboard.empty icon="bell">{{ __('You’re all caught up.') }}</x-dashboard.empty>
                    @else
                        <div class="-mx-2 divide-y divide-zinc-100 dark:divide-white/5">
                            @foreach ($this->notifications as $comment)
                                <x-dashboard.notification :comment="$comment" :viewer="$viewer" wire:key="notification-{{ $comment->notification_id }}" />
                            @endforeach
                        </div>
                    @endif
                </flux:card.body>
            </flux:card>
        </div>
    </div>
</div>
