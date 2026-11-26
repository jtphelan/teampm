<?php

use App\Actions\Dashboard\DueBucket;
use App\Actions\Dashboard\DueDateWindow;
use App\Actions\Dashboard\MyTasks;
use App\Enums\TaskStatus;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
 * My Work: the viewer's tasks across their active projects, assigned to them or created by them, grouped by when
 * they are due on the viewer's own calendar (Overdue, Today, This week, Later, No due date, and Earlier for
 * completed tasks due before today). Filtered by status (incomplete by default) and project through the query string.
 *
 * The tab and filters are the only state; the tasks are viewer-dependent, so they live in uncached computed
 * properties that read through Task::visibleTo() (see MyTasks). Values that aren't valid fall back to the defaults.
 */
new #[Title('My Work')] class extends Component
{
    /**
     * The most tasks the page lists.
     */
    public const int LIMIT = 200;

    private const string INCOMPLETE = 'incomplete';

    private const string ALL = 'all';

    #[Url(except: MyTasks::ASSIGNED)]
    public string $tab = MyTasks::ASSIGNED;

    /**
     * 'incomplete' (the default), 'all', or a TaskStatus value.
     */
    #[Url(except: 'incomplete')]
    public string $status = self::INCOMPLETE;

    /**
     * A project id, or '' for every project.
     */
    #[Url(except: '')]
    public string $project = '';

    public function mount(): void
    {
        $this->normalizeFilters();
    }

    public function updated(): void
    {
        $this->normalizeFilters();
    }

    public function clearFilters(): void
    {
        $this->reset('status', 'project');
    }

    #[Computed]
    public function window(): DueDateWindow
    {
        return DueDateWindow::for($this->viewer());
    }

    /**
     * The tab's tasks matching the filters, soonest due first, one more than the limit to tell whether it was reached.
     *
     * @return Collection<int, Task>
     */
    #[Computed]
    public function tasks(): Collection
    {
        $myTasks = app(MyTasks::class);
        $status = TaskStatus::tryFrom($this->status);

        $tasks = $myTasks->orderByDueDate($myTasks->query($this->viewer(), $this->tab))
            ->when($this->status === self::INCOMPLETE, fn (Builder $query) => $query->where('tasks.status', '!=', TaskStatus::Completed->value))
            ->when($status !== null, fn (Builder $query) => $query->where('tasks.status', $status->value))
            ->when($this->project !== '', fn (Builder $query) => $query->where('tasks.project_id', (int) $this->project))
            ->limit(self::LIMIT + 1)
            ->get();

        return $myTasks->loadForRows($tasks, $this->viewer());
    }

    #[Computed]
    public function isTruncated(): bool
    {
        return $this->tasks->count() > self::LIMIT;
    }

    /**
     * @return list<array{bucket: DueBucket, tasks: Collection<int, Task>}>
     */
    #[Computed]
    public function groups(): array
    {
        return $this->window->group($this->tasks->take(self::LIMIT));
    }

    /**
     * The active projects the viewer may see that hold a task of this tab, plus the chosen one, by name.
     *
     * @return Collection<int, Project>
     */
    #[Computed]
    public function projectOptions(): Collection
    {
        $tabProjectIds = app(MyTasks::class)->query($this->viewer(), $this->tab)->select('tasks.project_id');

        return $this->activeProjects()
            ->where(fn (Builder $query) => $query
                ->whereIn('projects.id', $tabProjectIds)
                ->when($this->project !== '', fn (Builder $query) => $query->orWhere('projects.id', (int) $this->project)))
            ->orderBy('projects.name')
            ->orderBy('projects.id')
            ->get();
    }

    #[Computed]
    public function isFiltered(): bool
    {
        return $this->status !== self::INCOMPLETE || $this->project !== '';
    }

    /**
     * Fall back to the defaults for a tab, status or project that isn't one of the choices, including a project the
     * viewer may not see or that is archived.
     */
    private function normalizeFilters(): void
    {
        if (! in_array($this->tab, MyTasks::TABS, true)) {
            $this->tab = MyTasks::ASSIGNED;
        }

        if ($this->status !== self::INCOMPLETE && $this->status !== self::ALL && TaskStatus::tryFrom($this->status) === null) {
            $this->status = self::INCOMPLETE;
        }

        if ($this->project !== '' && (! ctype_digit($this->project) || ! $this->activeProjects()->whereKey((int) $this->project)->exists())) {
            $this->project = '';
        }
    }

    /**
     * @return Builder<Project>
     */
    private function activeProjects(): Builder
    {
        return Project::query()->visibleTo($this->viewer())->whereNull('projects.archived_at');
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
    $groups = $this->groups;
@endphp

<div class="space-y-6">
    <flux:heading size="xl" level="1">{{ __('My Work') }}</flux:heading>

    <flux:tabs wire:model.live="tab" data-test="my-work-tabs">
        <flux:tab name="assigned" icon="user" wire:key="my-work-tab-assigned">{{ __('Assigned to me') }}</flux:tab>
        <flux:tab name="created" icon="pencil-square" wire:key="my-work-tab-created">{{ __('Created by me') }}</flux:tab>
    </flux:tabs>

    <div class="flex flex-wrap items-center gap-3" data-test="my-work-filters">
        <flux:select wire:model.live="status" size="sm" :aria-label="__('Status')" class="w-full sm:w-44">
            <flux:select.option value="incomplete">{{ __('Incomplete') }}</flux:select.option>
            <flux:select.option value="all">{{ __('Any status') }}</flux:select.option>
            @foreach (App\Enums\TaskStatus::cases() as $statusOption)
                <flux:select.option :value="$statusOption->value" wire:key="status-{{ $statusOption->value }}">{{ $statusOption->label() }}</flux:select.option>
            @endforeach
        </flux:select>

        <flux:select wire:model.live="project" size="sm" :aria-label="__('Project')" class="w-full sm:w-64">
            <flux:select.option value="">{{ __('All projects') }}</flux:select.option>
            @foreach ($this->projectOptions as $projectOption)
                <flux:select.option :value="$projectOption->id" wire:key="project-{{ $projectOption->id }}">{{ $projectOption->name }}</flux:select.option>
            @endforeach
        </flux:select>

        @if ($this->isFiltered)
            <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="clearFilters">{{ __('Clear filters') }}</flux:button>
        @endif
    </div>

    @if ($groups === [])
        <div class="rounded-xl border border-dashed border-zinc-300 dark:border-zinc-600" data-test="my-work-empty">
            <x-dashboard.empty icon="clipboard-document-check">
                @if ($this->isFiltered)
                    {{ __('No tasks match these filters.') }}
                @elseif ($tab === 'created')
                    {{ __('You have no open tasks that you created.') }}
                @else
                    {{ __('Nothing is assigned to you right now.') }}
                @endif
            </x-dashboard.empty>

            @if ($this->isFiltered)
                <div class="-mt-4 pb-6 text-center">
                    <flux:button size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</flux:button>
                </div>
            @endif
        </div>
    @else
        @if ($this->isTruncated)
            <flux:callout icon="information-circle" color="zinc" data-test="my-work-truncated">
                <flux:callout.text>{{ __('Showing the first :count tasks. Filter by project or status to see the rest.', ['count' => $this::LIMIT]) }}</flux:callout.text>
            </flux:callout>
        @endif

        <div class="space-y-8">
            @foreach ($groups as $group)
                @php($bucket = $group['bucket'])

                <section wire:key="due-bucket-{{ $bucket->value }}" data-due-bucket="{{ $bucket->value }}">
                    <div class="flex items-center gap-2 border-b border-zinc-200 pb-2 dark:border-zinc-700">
                        <flux:heading level="2" size="lg" :class="$bucket === App\Actions\Dashboard\DueBucket::Overdue ? 'text-red-600! dark:text-red-400!' : ''">{{ __($bucket->label()) }}</flux:heading>
                        <flux:badge size="sm" data-test="bucket-count">{{ $group['tasks']->count() }}</flux:badge>
                    </div>

                    <div class="divide-y divide-zinc-100 dark:divide-white/5">
                        @foreach ($group['tasks'] as $task)
                            <x-dashboard.task-row :task="$task" :viewer="$viewer" :window="$window" wire:key="my-work-task-{{ $task->id }}" />
                        @endforeach
                    </div>
                </section>
            @endforeach
        </div>
    @endif
</div>
