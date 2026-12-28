<?php

use App\Actions\TaskLists\CreateTaskList;
use App\Actions\TaskLists\DeleteTaskList;
use App\Actions\TaskLists\ReorderTaskLists;
use App\Actions\TaskLists\UpdateTaskList;
use App\Actions\Tasks\CreateTask;
use App\Actions\Tasks\MoveTask;
use App\Actions\Tasks\TaskRowActions;
use App\Actions\Tasks\UpdateTask;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
 * Serves projects.show, projects.task-lists.show and projects.tasks.show. Scoped bindings already 404 a list or task
 * from another project; mount() re-checks that and authorizes all three, so hidden lists and tasks 404 too.
 *
 * The tasks show as a list grouped by task list, or as a board with one column per status (?view=board), both filtered
 * through the query string. Everything they show is viewer-dependent, so it lives in uncached computed properties;
 * every action re-queries through visibleTo and authorizes through the shared actions.
 *
 * In the list, rows edit their task inline, as far as TaskRowActions allows the viewer: resources/js/inline-editing.js
 * drives the cells, the tag ×, the quick-actions toolbar and the projects.inline-editor component, which saves through
 * the same actions and dispatches task-updated.
 */
new class extends Component
{
    /**
     * @var list<string>
     */
    private const array VIEWS = ['list', 'board'];

    /**
     * How many of the most recently completed tasks the board's Completed column shows.
     */
    private const int BOARD_COMPLETED_LIMIT = 25;

    public Project $project;

    public ?TaskList $taskList = null;

    public ?Task $task = null;

    /**
     * 'list' (tasks grouped by task list) or 'board' (one column per status). Anything else falls back to 'list'.
     */
    #[Url(except: 'list')]
    public string $view = 'list';

    /**
     * Matches task titles only; descriptions are never searched.
     */
    #[Url(except: '')]
    public string $search = '';

    /**
     * '' (anyone), 'me' or 'unassigned' (nobody the viewer can see is assigned).
     */
    #[Url(except: '')]
    public string $assignee = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $priority = '';

    #[Url(except: '')]
    public string $tag = '';

    /**
     * Tuck completed tasks behind a "Show N completed tasks" toggle on each list.
     */
    #[Url(as: 'incomplete', except: true)]
    public bool $incompleteOnly = true;

    /**
     * The lists whose completed tasks are shown while completed tasks are tucked away.
     *
     * @var list<int>
     */
    public array $expandedLists = [];

    /**
     * The inline "Add a task" titles, keyed by list id.
     *
     * @var array<int|string, mixed>
     */
    public array $newTaskTitles = [];

    /**
     * The list being edited in the list form, or null when the form creates a list (admins only).
     */
    #[Locked]
    public ?int $editingListId = null;

    public string $listName = '';

    public string $listDescription = '';

    public function mount(Project $project, ?TaskList $taskList = null, ?Task $task = null): void
    {
        Gate::authorize('view', $project);

        if ($taskList !== null) {
            abort_unless($taskList->project_id === $project->id, 404);

            Gate::authorize('view', $taskList);
        }

        if ($task !== null) {
            abort_unless($task->project_id === $project->id, 404);

            Gate::authorize('view', $task);
        }

        $this->project = $project;
        $this->taskList = $taskList;
        $this->task = $task;

        $this->ensureValidView();
    }

    public function updatedView(): void
    {
        $this->ensureValidView();
    }

    /**
     * The flyout and the inline editor dispatch this after changing a task. Handling it re-renders the list, and the
     * uncached computed properties re-query everything it shows.
     */
    #[On('task-updated')]
    public function refreshTasks(?int $taskId = null): void
    {
        //
    }

    /**
     * The lists shown, in order: every list the viewer may see, or only the routed list. Admins also get the count of
     * every task in each list, trashed ones included, which decides whether a list can be deleted.
     *
     * @return Collection<int, TaskList>
     */
    #[Computed]
    public function lists(): Collection
    {
        $viewer = $this->viewer();

        return $this->project->taskLists()
            ->visibleTo($viewer)
            ->when($this->taskList !== null, fn (Builder $query) => $query->whereKey($this->taskList?->id))
            ->when($this->canManage, fn (Builder $query) => $query->withCount([
                'tasks as all_tasks_count' => fn (Builder $tasks) => $tasks->withTrashed(),
            ]))
            ->orderBy('id')
            ->get();
    }

    /**
     * The tasks shown in the lists, in order. Assignees are limited to people the viewer may see, and the comment and
     * file counts to what the viewer may see. Each task gets its (already loaded) list, which the policy checks behind
     * the row actions read.
     *
     * @return Collection<int, Task>
     */
    #[Computed]
    public function tasks(): Collection
    {
        $lists = $this->lists->keyBy('id');

        if ($lists->isEmpty()) {
            return new Collection;
        }

        $tasks = $this->withRowDetails($this->filteredTasks())
            ->whereIn('task_list_id', $lists->keys()->all())
            ->when($this->hidesCompleted(), fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('status', '!=', TaskStatus::Completed)
                ->orWhereIn('task_list_id', $this->expandedListIds())))
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->each(fn (Task $task) => $task->setRelation('taskList', $lists->get($task->task_list_id)));

        return $this->withOnlyVisibleAssignees($tasks);
    }

    /**
     * What the viewer may do from each row (TaskRowActions), keyed by task id: the fields the inline editor may change
     * and the flyout shortcuts.
     *
     * @return array<int, list<string>>
     */
    #[Computed]
    public function rowActions(): array
    {
        $viewer = $this->viewer();
        $rowActions = app(TaskRowActions::class);

        return $this->tasks
            ->mapWithKeys(fn (Task $task): array => [$task->id => $rowActions->for($viewer, $task)])
            ->all();
    }

    /**
     * @return \Illuminate\Support\Collection<int|string, Collection<int, Task>>
     */
    #[Computed]
    public function tasksByList(): \Illuminate\Support\Collection
    {
        return $this->tasks->groupBy('task_list_id');
    }

    /**
     * How many completed tasks matching the filters each list has, while completed tasks are tucked away.
     *
     * @return array<int, int>
     */
    #[Computed]
    public function completedCounts(): array
    {
        $listIds = $this->lists->modelKeys();

        if (! $this->hidesCompleted() || $listIds === []) {
            return [];
        }

        return $this->filteredTasks()
            ->whereIn('task_list_id', $listIds)
            ->where('status', TaskStatus::Completed)
            ->toBase()
            ->selectRaw('task_list_id, count(*) as aggregate')
            ->groupBy('task_list_id')
            ->pluck('aggregate', 'task_list_id')
            ->mapWithKeys(fn (mixed $count, mixed $listId): array => [(int) $listId => (int) $count])
            ->all();
    }

    #[Computed]
    public function showsBoard(): bool
    {
        return $this->view === 'board';
    }

    /**
     * The board: one column per status, with the cards shown, how many tasks matching the filters have that status, and
     * what the viewer may drag. The Completed column shows only the most recently completed tasks. Cards are ordered by
     * list, then due date (undated last), then position in the list; the board has no manual order.
     *
     * Dragging follows TaskPolicy: a card is draggable when the viewer may give it another status, and a column takes
     * drops when the viewer may give some card its status. moveTaskOnBoard() still authorizes every move.
     *
     * @return list<array{status: TaskStatus, tasks: Collection<int, Task>, count: int, sortable: bool, draggable: list<int>}>
     */
    #[Computed]
    public function boardColumns(): array
    {
        $lists = $this->lists->keyBy('id');
        $listIds = $this->lists->modelKeys();

        if ($listIds === []) {
            return [];
        }

        $boardTasks = fn (): Builder => $this->filteredTasks(byStatus: false)->whereIn('task_list_id', $listIds);

        $counts = $boardTasks()
            ->toBase()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $open = $this->withRowDetails($boardTasks())->where('status', '!=', TaskStatus::Completed)->get();

        $recentlyCompleted = $this->withRowDetails($boardTasks())
            ->where('status', TaskStatus::Completed)
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->limit(self::BOARD_COMPLETED_LIMIT)
            ->get();

        $listOrder = array_flip($listIds);
        $sortKey = fn (Task $task): array => [
            $listOrder[$task->task_list_id] ?? PHP_INT_MAX,
            $task->due_on?->toDateString() ?? '9999-12-31',
            $task->position,
            $task->id,
        ];

        $tasks = $this->withOnlyVisibleAssignees($open->concat($recentlyCompleted))
            ->each(fn (Task $task) => $task->setRelation('taskList', $lists->get($task->task_list_id)))
            ->sort(fn (Task $a, Task $b): int => $sortKey($a) <=> $sortKey($b))
            ->values();

        $movableTo = $tasks->mapWithKeys(fn (Task $task): array => [$task->id => Gate::allows('updateField', [$task, 'status'])
            ? array_values(array_filter(TaskStatus::cases(), fn (TaskStatus $to): bool => Gate::allows('updateStatus', [$task, $to])))
            : []]);

        return array_map(function (TaskStatus $status) use ($tasks, $counts, $movableTo): array {
            $columnTasks = $tasks->filter(fn (Task $task): bool => $task->status === $status)->values();
            $draggable = $columnTasks
                ->filter(fn (Task $task): bool => collect($movableTo[$task->id])->contains(fn (TaskStatus $to): bool => $to !== $status))
                ->modelKeys();

            return [
                'status' => $status,
                'tasks' => $columnTasks,
                'count' => (int) ($counts[$status->value] ?? 0),
                'sortable' => $draggable !== [] || $movableTo->contains(fn (array $statuses): bool => in_array($status, $statuses, true)),
                'draggable' => array_values($draggable),
            ];
        }, TaskStatus::cases());
    }

    /**
     * The list view of every completed task matching the board's other filters, for the Completed column's link.
     */
    #[Computed]
    public function completedListUrl(): string
    {
        $query = [
            ...array_filter(
                ['search' => trim($this->search), 'assignee' => $this->assignee, 'priority' => $this->priority, 'tag' => $this->tag],
                fn (string $value): bool => $value !== '',
            ),
            'status' => TaskStatus::Completed->value,
        ];

        return $this->taskList === null
            ? route('projects.show', [$this->project, ...$query])
            : route('projects.task-lists.show', [$this->project, $this->taskList, ...$query]);
    }

    /**
     * The tags on tasks in this project that the viewer can see, for the tag filter.
     *
     * @return Collection<int, Tag>
     */
    #[Computed]
    public function tags(): Collection
    {
        $viewer = $this->viewer();

        return Tag::query()
            ->whereHas('tasks', fn (Builder $tasks) => $tasks->where('tasks.project_id', $this->project->id)->visibleTo($viewer))
            ->orderBy('name')
            ->get();
    }

    /**
     * Admins manage lists, complete tasks, reorder by drag and drop and see the hidden-flag indicators.
     */
    #[Computed]
    public function canManage(): bool
    {
        return Gate::allows('create', [TaskList::class, $this->project]);
    }

    #[Computed]
    public function canReorderLists(): bool
    {
        return $this->taskList === null && Gate::allows('reorder', [TaskList::class, $this->project]);
    }

    #[Computed]
    public function canCreateTasks(): bool
    {
        return Gate::allows('create', [Task::class, $this->project]);
    }

    /**
     * Whether any filter narrows the tasks shown (the incomplete-only toggle aside, and the status filter on the board,
     * whose columns are the statuses).
     */
    #[Computed]
    public function isFiltered(): bool
    {
        return trim($this->search) !== '' || $this->assignee !== '' || ($this->status !== '' && ! $this->showsBoard)
            || $this->priority !== '' || $this->tag !== '';
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'assignee', 'status', 'priority', 'tag', 'incompleteOnly', 'expandedLists');
    }

    public function toggleCompletedTasks(int $listId): void
    {
        $listId = $this->visibleList($listId)->id;

        $this->expandedLists = in_array($listId, $this->expandedListIds(), true)
            ? array_values(array_diff($this->expandedListIds(), [$listId]))
            : [...$this->expandedListIds(), $listId];
    }

    /**
     * Inline "Add a task": only the title is sent, so CreateTask applies the viewer's defaults (a client's task
     * starts hidden from subcontractors, a subcontractor's from clients).
     */
    public function createTask(int $listId): void
    {
        $list = $this->visibleList($listId);
        $title = $this->newTaskTitles[$listId] ?? '';

        try {
            app(CreateTask::class)->handle($this->viewer(), $list, ['title' => is_string($title) ? $title : '']);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages([
                'newTaskTitles.'.$listId => $exception->errors()['title'] ?? $exception->getMessage(),
            ]);
        }

        unset($this->newTaskTitles[$listId]);
    }

    /**
     * The completion circle: admins toggle a task between Completed and Not started.
     */
    public function toggleComplete(int $taskId): void
    {
        $task = $this->visibleTask($taskId);

        app(UpdateTask::class)->handle($this->viewer(), $task, [
            'status' => $task->status === TaskStatus::Completed ? TaskStatus::NotStarted : TaskStatus::Completed,
        ]);
    }

    /**
     * wire:sort handler for task rows, within a list or between lists. The position counts only the rows on screen,
     * so it is translated to a position among all of the list's tasks before MoveTask (admins only) runs.
     *
     * Translating the position reads the lists and tasks before the move, so those memoized computed properties are
     * cleared afterwards; otherwise this request would re-render the rows (and list counts) from before the move.
     */
    public function sortTask(int|string $taskId, int|string $position, int|string $listId): void
    {
        $task = $this->visibleTask((int) $taskId);
        $toList = $this->visibleList((int) $listId);

        app(MoveTask::class)->handle(
            $this->viewer(),
            $task,
            $toList,
            $this->positionAmongAllTasks($task, $toList, (int) $position),
        );

        unset($this->lists, $this->tasks, $this->tasksByList);
    }

    /**
     * wire:sort handler for board cards: gives the task the status of the column it was dropped into through UpdateTask,
     * which authorizes the change. The board has no manual order, so the drop position is ignored. A move the viewer may
     * not make (a client's, a subcontractor's into or out of Completed, or a forged call) changes nothing: the re-render
     * puts the card back and a toast says why.
     */
    public function moveTaskOnBoard(int|string $taskId, int|string $position, string $status): void
    {
        $task = $this->visibleTask((int) $taskId);

        try {
            app(UpdateTask::class)->handle($this->viewer(), $task, ['status' => $status]);
        } catch (AuthorizationException) {
            $to = TaskStatus::tryFrom($status);

            Flux::toast(
                variant: 'danger',
                text: $to === null
                    ? __('You can’t move this task there.')
                    : __('You can’t move this task to :status.', ['status' => $to->label()]),
            );
        }
    }

    /**
     * wire:sort handler for the lists themselves (admins only).
     */
    public function sortList(int|string $listId, int|string $position): void
    {
        app(ReorderTaskLists::class)->handle($this->viewer(), $this->visibleList((int) $listId), (int) $position);
    }

    public function startCreatingList(): void
    {
        Gate::authorize('create', [TaskList::class, $this->visibleProject()]);

        $this->reset('editingListId', 'listName', 'listDescription');
        $this->resetValidation();
        $this->modal('task-list-form')->show();
    }

    public function editList(int $listId): void
    {
        $list = $this->visibleList($listId);

        Gate::authorize('update', $list);

        $this->editingListId = $list->id;
        $this->listName = $list->name;
        $this->listDescription = (string) $list->description;
        $this->resetValidation();
        $this->modal('task-list-form')->show();
    }

    public function saveList(): void
    {
        $data = ['name' => $this->listName, 'description' => $this->listDescription];

        if ($this->editingListId === null) {
            app(CreateTaskList::class)->handle($this->viewer(), $this->visibleProject(), $data);
        } else {
            app(UpdateTaskList::class)->handle($this->viewer(), $this->visibleList($this->editingListId), $data);
        }

        $this->reset('editingListId', 'listName', 'listDescription');
        $this->modal('task-list-form')->close();
    }

    public function toggleListHidden(int $listId, string $flag): void
    {
        abort_unless(in_array($flag, ['hidden_from_clients', 'hidden_from_subcontractors'], true), 404);

        $list = $this->visibleList($listId);

        app(UpdateTaskList::class)->handle($this->viewer(), $list, [$flag => ! $list->getAttribute($flag)]);
    }

    public function deleteList(int $listId): void
    {
        app(DeleteTaskList::class)->handle($this->viewer(), $this->visibleList($listId));

        if ($this->taskList?->id === $listId) {
            $this->redirectRoute('projects.show', $this->project, navigate: true);
        }
    }

    public function render(): View
    {
        return $this->view()->title($this->project->name);
    }

    private function ensureValidView(): void
    {
        if (! in_array($this->view, self::VIEWS, true)) {
            $this->view = 'list';
        }
    }

    /**
     * The viewer's tasks in this project matching the filters, before completed tasks are tucked away. The board leaves
     * the status filter out, because its columns are the statuses.
     *
     * @return Builder<Task>
     */
    private function filteredTasks(bool $byStatus = true): Builder
    {
        $viewer = $this->viewer();
        $search = trim($this->search);
        $status = $this->statusFilter();
        $priority = ctype_digit($this->priority) ? TaskPriority::tryFrom((int) $this->priority) : null;
        $tagId = ctype_digit($this->tag) ? (int) $this->tag : null;

        return Task::query()
            ->where('project_id', $this->project->id)
            ->visibleTo($viewer)
            ->when($search !== '', fn (Builder $query) => $query->whereContains('title', $search))
            ->when($byStatus && $status !== null, fn (Builder $query) => $query->where('status', $status))
            ->when($priority !== null, fn (Builder $query) => $query->where('priority', $priority))
            ->when($tagId !== null, fn (Builder $query) => $query->whereHas('tags', fn (Builder $tags) => $tags->whereKey($tagId)))
            ->when($this->assignee === 'me', fn (Builder $query) => $query->whereHas(
                'assignees',
                fn (Builder $assignees) => $assignees->whereKey($viewer->id),
            ))
            // "Unassigned" means nobody the viewer can see is assigned, so it never hints at hidden assignees.
            ->when($this->assignee === 'unassigned', fn (Builder $query) => $query->whereDoesntHave(
                'assignees',
                fn (Builder $assignees) => $assignees->whereIn(
                    'users.type',
                    array_map(fn (UserType $type): string => $type->value, $viewer->type->visibleUserTypes()),
                ),
            ));
    }

    /**
     * Load what a task row or board card shows: assignees, tags, and the comment and file counts the viewer may see.
     *
     * @param  Builder<Task>  $query
     * @return Builder<Task>
     */
    private function withRowDetails(Builder $query): Builder
    {
        $viewer = $this->viewer();

        return $query
            ->with([
                'assignees' => fn ($assignees) => $assignees->orderBy('users.name'),
                'tags' => fn ($tags) => $tags->orderBy('tags.name'),
            ])
            ->withCount([
                'comments as visible_comments_count' => fn (Builder $comments) => $comments->visibleTo($viewer),
                'attachments as visible_attachments_count' => fn (Builder $attachments) => $attachments->visibleTo($viewer),
            ]);
    }

    /**
     * Limit each task's loaded assignees to the people the viewer may see.
     *
     * @param  Collection<int, Task>  $tasks
     * @return Collection<int, Task>
     */
    private function withOnlyVisibleAssignees(Collection $tasks): Collection
    {
        $viewer = $this->viewer();

        return $tasks->each(fn (Task $task) => $task->setRelation(
            'assignees',
            $task->assignees->filter(fn (User $assignee): bool => $viewer->canSee($assignee))->values(),
        ));
    }

    private function statusFilter(): ?TaskStatus
    {
        return TaskStatus::tryFrom($this->status);
    }

    /**
     * Completed tasks are tucked away unless the viewer turned that off or filters by status.
     */
    private function hidesCompleted(): bool
    {
        return $this->incompleteOnly && $this->statusFilter() === null;
    }

    /**
     * @return list<int>
     */
    private function expandedListIds(): array
    {
        return array_values(array_unique(array_filter(
            array_map(fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $this->expandedLists),
        )));
    }

    /**
     * Translate a drop position among the rows on screen into a position among all of the list's tasks, which
     * include rows the filters hide: right after the row now above it, or before the first row when dropped on top.
     */
    private function positionAmongAllTasks(Task $task, TaskList $list, int $position): int
    {
        $allIds = Task::query()
            ->where('task_list_id', $list->id)
            ->whereKeyNot($task->id)
            ->orderBy('position')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $shownIds = array_values($this->tasks
            ->where('task_list_id', $list->id)
            ->reject(fn (Task $shown): bool => $shown->is($task))
            ->modelKeys());

        if ($shownIds === []) {
            return count($allIds);
        }

        if ($position <= 0) {
            return (int) array_search($shownIds[0], $allIds, true);
        }

        $above = $shownIds[min($position, count($shownIds)) - 1];

        return (int) array_search($above, $allIds, true) + 1;
    }

    private function visibleProject(): Project
    {
        return Project::query()->visibleTo($this->viewer())->findOrFail($this->project->id);
    }

    private function visibleList(int $listId): TaskList
    {
        return $this->visibleProject()->taskLists()->visibleTo($this->viewer())->findOrFail($listId);
    }

    private function visibleTask(int $taskId): Task
    {
        return Task::query()
            ->where('project_id', $this->visibleProject()->id)
            ->visibleTo($this->viewer())
            ->findOrFail($taskId);
    }

    private function viewer(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
};
?>

<x-slot:breadcrumbs>
    <livewire:navigation.breadcrumbs :project="$project" :task-list="$taskList" :task="$task" wire:key="page-breadcrumbs" />
</x-slot:breadcrumbs>

<div class="space-y-6">
    @php
        $viewer = auth()->user();
        $canManage = $this->canManage;
        $showsBoard = $this->showsBoard;
    @endphp

    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0">
            <flux:heading size="xl" level="1">{{ $project->name }}</flux:heading>

            @if ($taskList)
                <flux:subheading>{{ $taskList->name }}</flux:subheading>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if ($taskList)
                <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('projects.show', $project)" wire:navigate>{{ __('All lists') }}</flux:button>
            @endif

            <flux:radio.group wire:model.live="view" variant="segmented" size="sm" :aria-label="__('View')" data-test="view-toggle">
                <flux:radio value="list" icon="list-bullet" :label="__('List')" />
                <flux:radio value="board" icon="view-columns" :label="__('Board')" />
            </flux:radio.group>

            <flux:button size="sm" icon="paper-clip" :href="route('projects.files', $project)" wire:navigate data-test="project-files-link">{{ __('Files') }}</flux:button>
            <flux:button size="sm" icon="book-open" :href="route('projects.notebooks.index', $project)" wire:navigate data-test="project-notebooks-link">{{ __('Notebooks') }}</flux:button>
            <flux:button size="sm" icon="bolt" :href="route('projects.activity', $project)" wire:navigate data-test="project-activity-link">{{ __('Activity') }}</flux:button>

            @if ($canManage)
                <flux:button size="sm" icon="cog-6-tooth" :href="route('projects.settings', $project)" wire:navigate>{{ __('Settings') }}</flux:button>

                @unless ($taskList)
                    <flux:button size="sm" variant="primary" icon="plus" wire:click="startCreatingList" data-test="add-task-list">{{ __('Add task list') }}</flux:button>
                @endunless
            @endif
        </div>
    </div>

    <div class="flex flex-wrap items-center gap-3" data-test="task-filters">
        <flux:input
            wire:model.live.debounce.300ms="search"
            size="sm"
            icon="magnifying-glass"
            clearable
            :placeholder="__('Search task titles…')"
            :aria-label="__('Search task titles')"
            class="w-full sm:w-64"
        />

        <flux:select wire:model.live="assignee" size="sm" :aria-label="__('Assignee')" class="w-full sm:w-44">
            <flux:select.option value="">{{ __('Anyone') }}</flux:select.option>
            <flux:select.option value="me">{{ __('Assigned to me') }}</flux:select.option>
            <flux:select.option value="unassigned">{{ __('Unassigned') }}</flux:select.option>
        </flux:select>

        @unless ($showsBoard)
            <flux:select wire:model.live="status" size="sm" :aria-label="__('Status')" class="w-full sm:w-40">
                <flux:select.option value="">{{ __('Any status') }}</flux:select.option>
                @foreach (App\Enums\TaskStatus::cases() as $statusOption)
                    <flux:select.option :value="$statusOption->value" wire:key="status-{{ $statusOption->value }}">{{ $statusOption->label() }}</flux:select.option>
                @endforeach
            </flux:select>
        @endunless

        <flux:select wire:model.live="priority" size="sm" :aria-label="__('Priority')" class="w-full sm:w-40">
            <flux:select.option value="">{{ __('Any priority') }}</flux:select.option>
            @foreach (App\Enums\TaskPriority::cases() as $priorityOption)
                <flux:select.option :value="$priorityOption->value" wire:key="priority-{{ $priorityOption->value }}">{{ $priorityOption->label() }}</flux:select.option>
            @endforeach
        </flux:select>

        @if ($this->tags->isNotEmpty() || $tag !== '')
            <flux:select wire:model.live="tag" size="sm" :aria-label="__('Tag')" class="w-full sm:w-40">
                <flux:select.option value="">{{ __('Any tag') }}</flux:select.option>
                @foreach ($this->tags as $tagOption)
                    <flux:select.option :value="$tagOption->id" wire:key="tag-{{ $tagOption->id }}">{{ $tagOption->name }}</flux:select.option>
                @endforeach
            </flux:select>
        @endif

        @unless ($showsBoard)
            <flux:switch wire:model.live="incompleteOnly" :label="__('Incomplete only')" align="left" />
        @endunless

        @if ($this->isFiltered || (! $incompleteOnly && ! $showsBoard))
            <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="clearFilters">{{ __('Clear filters') }}</flux:button>
        @endif
    </div>

    @if ($this->lists->isEmpty())
        <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-12 text-center dark:border-zinc-600" data-test="lists-empty">
            <flux:icon.queue-list class="mx-auto mb-3 size-8 text-zinc-400" />
            <flux:heading>{{ __('This project has no task lists yet.') }}</flux:heading>

            @if ($canManage)
                <flux:button class="mt-4" size="sm" variant="primary" icon="plus" wire:click="startCreatingList">{{ __('Add task list') }}</flux:button>
            @endif
        </div>
    @elseif ($showsBoard)
        @php
            // Cards drag from anywhere (SortableJS ignores the title link, so a click still opens the flyout). On touch
            // screens a drag starts after a short press, so swiping still scrolls the board.
            $boardSortConfig = '{ delay: 150, delayOnTouchOnly: true }';
        @endphp

        <flux:kanban class="overflow-x-auto pb-2 *:min-w-64 *:flex-1" data-test="task-board">
            @foreach ($this->boardColumns as $column)
                @php
                    $columnStatus = $column['status'];
                    $isSortable = $column['sortable'];
                    $hasMoreCompleted = $columnStatus === App\Enums\TaskStatus::Completed && $column['count'] > $column['tasks']->count();
                @endphp

                <flux:kanban.column class="flex h-full w-full! max-w-none! flex-col dark:bg-zinc-900/50" wire:key="board-column-{{ $columnStatus->value }}" data-board-column="{{ $columnStatus->value }}">
                    {{-- While a card is dragged the header lets it through to the cards area, which reaches up behind it. --}}
                    <flux:kanban.column.header class="relative z-10 in-[.sorting]:pointer-events-none">
                        <flux:heading>{{ $columnStatus->label() }}</flux:heading>

                        <flux:badge size="sm" :title="trans_choice(':count task|:count tasks', $column['count'], ['count' => $column['count']])"><span data-test="board-count-{{ $columnStatus->value }}">{{ $column['count'] }}</span></flux:badge>
                    </flux:kanban.column.header>

                    {{-- Only the cards area takes drops, so it fills the whole column, however few cards it holds. --}}
                    <div class="relative -mt-12 flex-1">
                        <flux:kanban.column.cards
                            :wire:sort="$isSortable ? 'moveTaskOnBoard' : null"
                            :wire:sort:group="$isSortable ? 'board' : null"
                            :wire:sort:group-id="$isSortable ? $columnStatus->value : null"
                            :wire:sort:config="$isSortable ? $boardSortConfig : null"
                            class="h-full min-h-64 pt-12!"
                            data-test="board-cards-{{ $columnStatus->value }}"
                        >
                            @foreach ($column['tasks'] as $boardTask)
                                @php
                                    $isDraggable = in_array($boardTask->id, $column['draggable'], true);
                                @endphp

                                <x-projects.board-card
                                    :task="$boardTask"
                                    :project="$project"
                                    :viewer="$viewer"
                                    :draggable="$isDraggable"
                                    :show-list="$taskList === null"
                                    :can-manage="$canManage"
                                    wire:key="board-task-{{ $boardTask->id }}"
                                    :wire:sort:item="$isDraggable ? $boardTask->id : null"
                                />
                            @endforeach
                        </flux:kanban.column.cards>

                        @if ($column['tasks']->isEmpty())
                            <div class="pointer-events-none absolute inset-0 grid place-items-center px-2 pt-12 pb-2">
                                <flux:text size="sm">{{ $this->isFiltered ? __('No tasks match these filters.') : __('No tasks.') }}</flux:text>
                            </div>
                        @endif
                    </div>

                    @if ($hasMoreCompleted)
                        <flux:kanban.column.footer>
                            <flux:button
                                variant="subtle"
                                size="sm"
                                icon="check-circle"
                                align="start"
                                :href="$this->completedListUrl"
                                wire:navigate
                                data-test="show-all-completed"
                            >{{ trans_choice('Show all :count completed task|Show all :count completed tasks', $column['count'], ['count' => $column['count']]) }}</flux:button>
                        </flux:kanban.column.footer>
                    @endif
                </flux:kanban.column>
            @endforeach
        </flux:kanban>
    @else
        @php
            $rowActions = $this->rowActions;
        @endphp

        {{-- Inline editing: resources/js/inline-editing.js, the quick-actions toolbar and the inline editor. --}}
        <div x-data="inlineEditing" data-test="inline-editing">
            <div
                class="space-y-8"
                @if ($this->canReorderLists) wire:sort="sortList" @endif
                data-test="task-lists"
            >
                @foreach ($this->lists as $list)
                    @php
                        $listTasks = $this->tasksByList->get($list->id, new Illuminate\Database\Eloquent\Collection);
                        $completedCount = $this->completedCounts[$list->id] ?? 0;
                        $isExpanded = in_array($list->id, $expandedLists);
                        $taskCount = $listTasks->count() + ($isExpanded ? 0 : $completedCount);
                    @endphp

                    <section
                        wire:key="task-list-{{ $list->id }}"
                        @if ($this->canReorderLists) wire:sort:item="{{ $list->id }}" @endif
                        x-data="{ open: true }"
                        data-task-list="{{ $list->id }}"
                    >
                        <div class="flex items-center gap-2 border-b border-zinc-200 pb-2 dark:border-zinc-700">
                            @if ($this->canReorderLists)
                                <span wire:sort:handle class="cursor-grab text-zinc-300 active:cursor-grabbing dark:text-zinc-600" aria-hidden="true">
                                    <flux:icon.bars-2 variant="mini" />
                                </span>
                            @endif

                            <flux:button
                                variant="ghost"
                                size="xs"
                                square
                                icon="chevron-down"
                                x-on:click="open = ! open"
                                x-bind:aria-expanded="open"
                                x-bind:class="open ? '' : '[&_svg]:-rotate-90'"
                                :aria-label="__('Collapse or expand :list', ['list' => $list->name])"
                            />

                            <flux:heading level="2" size="lg" class="min-w-0 truncate">
                                <flux:link :href="route('projects.task-lists.show', [$project, $list])" wire:navigate variant="ghost">{{ $list->name }}</flux:link>
                            </flux:heading>

                            <flux:badge size="sm" :title="trans_choice(':count task|:count tasks', $taskCount, ['count' => $taskCount])"><span data-test="task-count-{{ $list->id }}">{{ $taskCount }}</span></flux:badge>

                            @if ($canManage)
                                <x-projects.hidden-flags :record="$list" />
                            @endif

                            <flux:spacer />

                            @if ($this->canCreateTasks)
                                <flux:button
                                    variant="ghost"
                                    size="sm"
                                    square
                                    icon="plus"
                                    x-on:click="$dispatch('new-task', { listId: {{ $list->id }} })"
                                    :aria-label="__('New task in :list', ['list' => $list->name])"
                                    data-test="new-task-{{ $list->id }}"
                                />
                            @endif

                            @if ($canManage)
                                <flux:dropdown position="bottom" align="end">
                                    <flux:button variant="ghost" size="sm" square icon="ellipsis-horizontal" :aria-label="__('List actions for :list', ['list' => $list->name])" />

                                    <flux:menu>
                                        <flux:menu.item icon="pencil-square" wire:click="editList({{ $list->id }})">{{ __('Rename or edit description') }}</flux:menu.item>

                                        <flux:menu.separator />

                                        <flux:menu.item
                                            :icon="$list->hidden_from_clients ? 'eye' : 'eye-slash'"
                                            wire:click="toggleListHidden({{ $list->id }}, 'hidden_from_clients')"
                                        >{{ $list->hidden_from_clients ? __('Show to clients') : __('Hide from clients') }}</flux:menu.item>

                                        <flux:menu.item
                                            :icon="$list->hidden_from_subcontractors ? 'eye' : 'eye-slash'"
                                            wire:click="toggleListHidden({{ $list->id }}, 'hidden_from_subcontractors')"
                                        >{{ $list->hidden_from_subcontractors ? __('Show to subcontractors') : __('Hide from subcontractors') }}</flux:menu.item>

                                        @if ((int) $list->all_tasks_count === 0)
                                            <flux:menu.separator />

                                            <flux:menu.item
                                                variant="danger"
                                                icon="trash"
                                                wire:click="deleteList({{ $list->id }})"
                                                wire:confirm="{{ __('Delete the list :list?', ['list' => $list->name]) }}"
                                            >{{ __('Delete list') }}</flux:menu.item>
                                        @endif
                                    </flux:menu>
                                </flux:dropdown>
                            @endif
                        </div>

                        <div x-show="open" class="space-y-2 pt-1">
                            @if (filled($list->description))
                                <flux:text class="px-2 pt-1 whitespace-pre-line">{{ $list->description }}</flux:text>
                            @endif

                            <div
                                @if ($canManage) wire:sort="sortTask" wire:sort:group="tasks" wire:sort:group-id="{{ $list->id }}" @endif
                                @class(['min-h-3' => $canManage])
                                data-test="task-rows-{{ $list->id }}"
                            >
                                @foreach ($listTasks as $listTask)
                                    <x-projects.task-row
                                        :task="$listTask"
                                        :project="$project"
                                        :viewer="$viewer"
                                        :can-manage="$canManage"
                                        :actions="$rowActions[$listTask->id] ?? []"
                                        wire:key="task-{{ $listTask->id }}"
                                        :wire:sort:item="$canManage ? $listTask->id : null"
                                    />
                                @endforeach
                            </div>

                            @if ($listTasks->isEmpty())
                                <flux:text size="sm" class="px-2 py-1">
                                    @if ($this->isFiltered)
                                        {{ __('No tasks match these filters.') }}
                                    @elseif ($completedCount > 0)
                                        {{ __('No open tasks.') }}
                                    @else
                                        {{ __('No tasks yet.') }}
                                    @endif
                                </flux:text>
                            @endif

                            @if ($completedCount > 0)
                                <flux:button
                                    variant="subtle"
                                    size="xs"
                                    icon="check-circle"
                                    wire:click="toggleCompletedTasks({{ $list->id }})"
                                    data-test="toggle-completed-{{ $list->id }}"
                                >
                                    {{ $isExpanded ? __('Hide completed tasks') : trans_choice('Show :count completed task|Show :count completed tasks', $completedCount, ['count' => $completedCount]) }}
                                </flux:button>
                            @endif

                            @if ($this->canCreateTasks)
                                <form wire:submit="createTask({{ $list->id }})" class="flex items-center gap-2 px-2" data-test="add-task-{{ $list->id }}">
                                    <flux:icon.plus variant="mini" class="shrink-0 text-zinc-400" />

                                    <flux:input
                                        wire:model="newTaskTitles.{{ $list->id }}"
                                        size="sm"
                                        variant="filled"
                                        :placeholder="__('Add a task')"
                                        :aria-label="__('Add a task to :list', ['list' => $list->name])"
                                        autocomplete="off"
                                    />
                                </form>

                                <flux:error name="newTaskTitles.{{ $list->id }}" class="px-2" />
                            @endif
                        </div>
                    </section>
                @endforeach
            </div>

            <x-projects.row-toolbar :actions="array_values(array_unique(array_merge([], ...array_values($rowActions))))" />

            <livewire:projects.inline-editor :project="$project" wire:key="inline-editor" />
        </div>
    @endif

    @if ($canManage)
        <flux:modal name="task-list-form" class="w-full md:w-[32rem]">
            <form wire:submit="saveList" class="space-y-6">
                <flux:heading size="lg">{{ $editingListId === null ? __('Add task list') : __('Edit task list') }}</flux:heading>

                <flux:field>
                    <flux:label>{{ __('Name') }}</flux:label>
                    <flux:input wire:model="listName" required />
                    <flux:error name="name" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Description') }}</flux:label>
                    <flux:textarea wire:model="listDescription" rows="3" />
                    <flux:error name="description" />
                </flux:field>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button type="submit" variant="primary">{{ $editingListId === null ? __('Add task list') : __('Save') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    @endif

    @if ($this->canCreateTasks)
        <livewire:projects.new-task :project="$project" wire:key="new-task" />
    @endif

    {{-- A fixed key: a generated one differs between page load and updates, which would rebuild the flyout and lose drafts. --}}
    <livewire:tasks.panel :project="$project" :task-id="$task?->id" wire:key="task-panel" />
</div>
