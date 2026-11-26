<?php

use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

/*
 * Forge-style breadcrumb switcher for the top bar: Project / Task list / Task, each a link plus a dropdown of its
 * siblings. Sibling lists always go through the visibleTo scopes and are capped. Stream C adds the flux:command search
 * for long lists and listens for task-panel-opened / task-panel-closed.
 */
new class extends Component
{
    /**
     * The most siblings a switcher dropdown lists.
     */
    public const int SIBLING_LIMIT = 50;

    public Project $project;

    public ?TaskList $taskList = null;

    public ?Task $task = null;

    public function mount(Project $project, ?TaskList $taskList = null, ?Task $task = null): void
    {
        $this->project = $project;
        $this->taskList = $taskList;
        $this->task = $task;
    }

    /**
     * The list segment: the routed list, or the open task's list.
     */
    #[Computed]
    public function currentList(): ?TaskList
    {
        if ($this->taskList !== null) {
            return $this->taskList;
        }

        if ($this->task === null) {
            return null;
        }

        return $this->project->taskLists()->visibleTo(Auth::user())->whereKey($this->task->task_list_id)->first();
    }

    /**
     * @return Collection<int, Project>
     */
    #[Computed]
    public function projects(): Collection
    {
        return Project::query()
            ->visibleTo(Auth::user())
            ->whereNull('archived_at')
            ->orderBy('name')
            ->limit(self::SIBLING_LIMIT)
            ->get();
    }

    /**
     * @return Collection<int, TaskList>
     */
    #[Computed]
    public function taskLists(): Collection
    {
        return $this->project->taskLists()
            ->visibleTo(Auth::user())
            ->limit(self::SIBLING_LIMIT)
            ->get();
    }

    /**
     * @return Collection<int, Task>
     */
    #[Computed]
    public function tasks(): Collection
    {
        if ($this->task === null || $this->currentList === null) {
            return new Collection;
        }

        return $this->project->tasks()
            ->visibleTo(Auth::user())
            ->where('task_list_id', $this->currentList->id)
            ->orderBy('position')
            ->limit(self::SIBLING_LIMIT)
            ->get();
    }
};
?>

<nav aria-label="{{ __('Breadcrumb') }}" class="flex min-w-0 items-center gap-1 text-sm" data-test="breadcrumbs">
    <div class="flex min-w-0 items-center gap-0.5" data-segment="project">
        <flux:link :href="route('projects.show', $project)" wire:navigate variant="subtle" class="truncate">{{ $project->name }}</flux:link>

        <flux:dropdown position="bottom" align="start">
            <flux:button variant="ghost" size="xs" square icon="chevrons-up-down" :aria-label="__('Switch project')" />

            <flux:navmenu class="max-h-80 overflow-y-auto">
                @foreach ($this->projects as $sibling)
                    <flux:navmenu.item
                        :href="route('projects.show', $sibling)"
                        wire:navigate
                        wire:key="breadcrumb-project-{{ $sibling->id }}"
                        :icon:trailing="$sibling->is($project) ? 'check' : null"
                    >{{ $sibling->name }}</flux:navmenu.item>
                @endforeach
            </flux:navmenu>
        </flux:dropdown>
    </div>

    @if ($this->currentList)
        <span class="text-zinc-300 dark:text-zinc-600" aria-hidden="true">/</span>

        <div class="flex min-w-0 items-center gap-0.5" data-segment="task-list">
            <flux:link :href="route('projects.task-lists.show', [$project, $this->currentList])" wire:navigate variant="subtle" class="truncate">{{ $this->currentList->name }}</flux:link>

            <flux:dropdown position="bottom" align="start">
                <flux:button variant="ghost" size="xs" square icon="chevrons-up-down" :aria-label="__('Switch task list')" />

                <flux:navmenu class="max-h-80 overflow-y-auto">
                    @foreach ($this->taskLists as $sibling)
                        <flux:navmenu.item
                            :href="route('projects.task-lists.show', [$project, $sibling])"
                            wire:navigate
                            wire:key="breadcrumb-list-{{ $sibling->id }}"
                            :icon:trailing="$sibling->is($this->currentList) ? 'check' : null"
                        >{{ $sibling->name }}</flux:navmenu.item>
                    @endforeach
                </flux:navmenu>
            </flux:dropdown>
        </div>
    @endif

    @if ($task)
        <span class="text-zinc-300 dark:text-zinc-600" aria-hidden="true">/</span>

        <div class="flex min-w-0 items-center gap-0.5" data-segment="task">
            <flux:link :href="route('projects.tasks.show', [$project, $task])" variant="subtle" class="truncate" data-task-link="{{ $task->id }}">{{ $task->title }}</flux:link>

            <flux:dropdown position="bottom" align="start">
                <flux:button variant="ghost" size="xs" square icon="chevrons-up-down" :aria-label="__('Switch task')" />

                <flux:navmenu class="max-h-80 overflow-y-auto">
                    @foreach ($this->tasks as $sibling)
                        <flux:navmenu.item
                            :href="route('projects.tasks.show', [$project, $sibling])"
                            data-task-link="{{ $sibling->id }}"
                            wire:key="breadcrumb-task-{{ $sibling->id }}"
                            :icon:trailing="$sibling->is($task) ? 'check' : null"
                        >{{ $sibling->title }}</flux:navmenu.item>
                    @endforeach
                </flux:navmenu>
            </flux:dropdown>
        </div>
    @endif
</nav>
