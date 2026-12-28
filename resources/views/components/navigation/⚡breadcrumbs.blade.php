<?php

use App\Enums\TaskStatus;
use App\Models\Notebook;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/*
 * Forge-style breadcrumb switcher for the top bar: Project / Task list / Task, each a link plus a dropdown of its
 * siblings. Project sub-pages (Files, Notebooks, Activity) pass a section instead, shown as a plain link after the project; a
 * notebook page adds the notebook, with a dropdown of the other notebooks the viewer may read. Sibling lists always go through the visibleTo scopes and are capped; past a dozen the dropdown becomes a
 * searchable flux:command. Task items carry data-task-link, so the task panel opens them in place.
 *
 * Listens for task-panel-opened {taskId} (shows that task and its list) and task-panel-closed (drops the task segment
 * and goes back to the page's own list, if any), and re-renders on task-updated.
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

    /**
     * The project sub-page shown after the project: 'files', 'notebooks' or 'activity', or null on the project's task
     * pages.
     */
    #[Locked]
    public ?string $section = null;

    public ?Notebook $notebook = null;

    public function mount(Project $project, ?TaskList $taskList = null, ?Task $task = null, ?string $section = null, ?Notebook $notebook = null): void
    {
        $this->project = $project;
        $this->taskList = $taskList;
        $this->task = $task;
        $this->section = $section;
        $this->notebook = $notebook;
    }

    /**
     * The section segment's label and link, if the page is a project sub-page.
     *
     * @return array{label: string, href: string}|null
     */
    #[Computed]
    public function sectionLink(): ?array
    {
        return match ($this->section) {
            'files' => ['label' => __('Files'), 'href' => route('projects.files', $this->project)],
            'notebooks' => ['label' => __('Notebooks'), 'href' => route('projects.notebooks.index', $this->project)],
            'activity' => ['label' => __('Activity'), 'href' => route('projects.activity', $this->project)],
            default => null,
        };
    }

    /**
     * The notebook segment: the open notebook, as long as the viewer may still read it.
     */
    #[Computed]
    public function currentNotebook(): ?Notebook
    {
        if ($this->notebook === null) {
            return null;
        }

        return $this->project->notebooks()->visibleTo($this->viewer())->whereKey($this->notebook->getKey())->first();
    }

    /**
     * The notebooks the viewer may read in the project, by title.
     *
     * @return Collection<int, Notebook>
     */
    #[Computed]
    public function notebooks(): Collection
    {
        if ($this->currentNotebook === null) {
            return new Collection;
        }

        return $this->project->notebooks()
            ->visibleTo($this->viewer())
            ->orderBy('title')
            ->orderBy('id')
            ->limit(self::SIBLING_LIMIT)
            ->get();
    }

    /**
     * The switcher items of the notebook segment.
     *
     * @return list<array{key: string, label: string, href: string, current: bool, taskId: int|null}>
     */
    #[Computed]
    public function notebookItems(): array
    {
        return $this->notebooks->map(fn (Notebook $sibling): array => [
            'key' => 'notebook-'.$sibling->id,
            'label' => $sibling->title,
            'href' => route('projects.notebooks.show', [$this->project, $sibling]),
            'current' => $sibling->is($this->currentNotebook),
            'taskId' => null,
        ])->values()->all();
    }

    #[On('task-panel-opened')]
    public function showTask(int $taskId): void
    {
        $this->task = $this->project->tasks()->visibleTo($this->viewer())->find($taskId);
        unset($this->currentTask, $this->currentList, $this->tasks, $this->switcherItems);
    }

    #[On('task-panel-closed')]
    public function hideTask(): void
    {
        $this->task = null;
        unset($this->currentTask, $this->currentList, $this->tasks, $this->switcherItems);
    }

    /**
     * A task's title or list may have changed; re-render.
     */
    #[On('task-updated')]
    public function refreshTask(): void {}

    /**
     * The task segment: the open task, as long as the viewer may still see it.
     */
    #[Computed]
    public function currentTask(): ?Task
    {
        if ($this->task === null) {
            return null;
        }

        return $this->project->tasks()->visibleTo($this->viewer())->whereKey($this->task->getKey())->first();
    }

    /**
     * The list segment: the open task's list, otherwise the routed list.
     */
    #[Computed]
    public function currentList(): ?TaskList
    {
        $listId = $this->currentTask?->task_list_id ?? $this->taskList?->getKey();

        if ($listId === null) {
            return null;
        }

        return $this->project->taskLists()->visibleTo($this->viewer())->whereKey($listId)->first();
    }

    /**
     * @return Collection<int, Project>
     */
    #[Computed]
    public function projects(): Collection
    {
        return Project::query()
            ->visibleTo($this->viewer())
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
            ->visibleTo($this->viewer())
            ->limit(self::SIBLING_LIMIT)
            ->get();
    }

    /**
     * The visible tasks in the current task's list, unfinished ones first.
     *
     * @return Collection<int, Task>
     */
    #[Computed]
    public function tasks(): Collection
    {
        if ($this->currentTask === null || $this->currentList === null) {
            return new Collection;
        }

        return $this->project->tasks()
            ->visibleTo($this->viewer())
            ->where('task_list_id', $this->currentList->id)
            ->orderByRaw('case when status = ? then 1 else 0 end', [TaskStatus::Completed->value])
            ->orderBy('position')
            ->orderBy('id')
            ->limit(self::SIBLING_LIMIT)
            ->get();
    }

    /**
     * The switcher items of each segment.
     *
     * @return array{projects: list<array{key: string, label: string, href: string, current: bool, taskId: int|null}>, lists: list<array{key: string, label: string, href: string, current: bool, taskId: int|null}>, tasks: list<array{key: string, label: string, href: string, current: bool, taskId: int|null}>}
     */
    #[Computed]
    public function switcherItems(): array
    {
        return [
            'projects' => $this->projects->map(fn (Project $sibling): array => [
                'key' => 'project-'.$sibling->id,
                'label' => $sibling->name,
                'href' => route('projects.show', $sibling),
                'current' => $sibling->is($this->project),
                'taskId' => null,
            ])->values()->all(),
            'lists' => $this->taskLists->map(fn (TaskList $sibling): array => [
                'key' => 'list-'.$sibling->id,
                'label' => $sibling->name,
                'href' => route('projects.task-lists.show', [$this->project, $sibling]),
                'current' => $sibling->is($this->currentList),
                'taskId' => null,
            ])->values()->all(),
            'tasks' => $this->tasks->map(fn (Task $sibling): array => [
                'key' => 'task-'.$sibling->id,
                'label' => $sibling->title,
                'href' => route('projects.tasks.show', [$this->project, $sibling]),
                'current' => $sibling->is($this->currentTask),
                'taskId' => $sibling->id,
            ])->values()->all(),
        ];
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
    $currentTask = $this->currentTask;
    $currentList = $this->currentList;
    $items = $this->switcherItems;
    $sectionLink = $this->sectionLink;
    $currentNotebook = $this->currentNotebook;
@endphp

<nav aria-label="{{ __('Breadcrumb') }}" class="flex min-w-0 items-center gap-1 text-sm" data-test="breadcrumbs">
    <div class="flex min-w-0 items-center gap-0.5" data-segment="project">
        <flux:link :href="route('projects.show', $project)" wire:navigate variant="subtle" class="max-w-40 truncate sm:max-w-64">{{ $project->name }}</flux:link>

        <x-navigation.switcher
            :label="__('Switch project')"
            :search-placeholder="__('Search projects…')"
            :items="$items['projects']"
        />
    </div>

    @if ($sectionLink)
        <span class="shrink-0 text-zinc-300 dark:text-zinc-600" aria-hidden="true">/</span>

        <div class="flex min-w-0 items-center gap-0.5" data-segment="section">
            <flux:link :href="$sectionLink['href']" wire:navigate variant="subtle" class="truncate">{{ $sectionLink['label'] }}</flux:link>
        </div>
    @endif

    @if ($currentNotebook)
        <span class="shrink-0 text-zinc-300 dark:text-zinc-600" aria-hidden="true">/</span>

        <div class="flex min-w-0 items-center gap-0.5" data-segment="notebook">
            <flux:link :href="route('projects.notebooks.show', [$project, $currentNotebook])" wire:navigate variant="subtle" class="max-w-48 truncate sm:max-w-64">{{ $currentNotebook->title }}</flux:link>

            <x-navigation.switcher
                :label="__('Switch notebook')"
                :search-placeholder="__('Search notebooks…')"
                :items="$this->notebookItems"
            />
        </div>
    @endif

    @if ($currentList)
        <span @class(['shrink-0 text-zinc-300 dark:text-zinc-600', 'max-sm:hidden' => $currentTask !== null]) aria-hidden="true">/</span>

        @if ($currentTask)
            <span class="shrink-0 whitespace-nowrap text-zinc-300 sm:hidden dark:text-zinc-600" aria-hidden="true">/ …</span>
        @endif

        <div @class(['flex min-w-0 items-center gap-0.5', 'max-sm:hidden' => $currentTask !== null]) data-segment="task-list">
            <flux:link :href="route('projects.task-lists.show', [$project, $currentList])" wire:navigate variant="subtle" class="max-w-48 truncate">{{ $currentList->name }}</flux:link>

            <x-navigation.switcher
                :label="__('Switch task list')"
                :search-placeholder="__('Search lists…')"
                :items="$items['lists']"
            />
        </div>
    @endif

    @if ($currentTask)
        <span class="shrink-0 text-zinc-300 dark:text-zinc-600" aria-hidden="true">/</span>

        <div class="flex min-w-0 items-center gap-0.5" data-segment="task">
            <flux:link :href="route('projects.tasks.show', [$project, $currentTask])" variant="subtle" class="truncate" data-task-link="{{ $currentTask->id }}">{{ $currentTask->title }}</flux:link>

            <x-navigation.switcher
                :label="__('Switch task')"
                :search-placeholder="__('Search tasks…')"
                :items="$items['tasks']"
            />
        </div>
    @endif
</nav>
