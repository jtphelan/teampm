<?php

use App\Actions\Tasks\AssignableUsers;
use App\Actions\Tasks\DeleteTask;
use App\Actions\Tasks\SyncTaskAssignees;
use App\Actions\Tasks\SyncTaskTags;
use App\Actions\Tasks\UpdateTask;
use App\Enums\Side;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonInterval;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/*
 * The body of the task flyout, keyed by task: header, fields, side descriptions, then the files, time and comments
 * components.
 *
 * Public properties hold only what the viewer may edit. Tag ids, assignee ids and the hidden flags stay empty unless
 * the viewer may change them, and a description is only loaded into a property while the viewer edits it, so the
 * other side's description never reaches a client's or subcontractor's snapshot or HTML.
 *
 * Every change re-queries the task through visibleTo, goes through UpdateTask, SyncTaskAssignees, SyncTaskTags or
 * DeleteTask (which authorize each field), and dispatches task-updated {taskId}. Deleting also dispatches
 * task-deleted {taskId}, which closes the panel.
 */
new class extends Component
{
    public Task $task;

    public string $title = '';

    public string $status = '';

    public string $priority = '';

    public ?string $dueOn = null;

    public string $estimateHours = '';

    public string $estimateMinutes = '';

    /**
     * Only filled for viewers who may manage the task's tags.
     *
     * @var list<string>
     */
    public array $tagIds = [];

    /**
     * Only filled for viewers who may assign the task.
     *
     * @var list<string>
     */
    public array $assigneeIds = [];

    /**
     * Whether the task is hidden from each side, keyed by side value. Only filled for viewers who may change it.
     *
     * @var array<string, bool>
     */
    public array $hiddenFrom = [];

    /**
     * The selected description tab, for viewers who see both sides.
     */
    public string $descriptionTab = '';

    #[Locked]
    public ?string $editingSide = null;

    public string $descriptionDraft = '';

    public function mount(Task $task): void
    {
        Gate::authorize('view', $task);

        $this->task = $task;
        $this->fillFields($task);
        $this->descriptionTab = count($this->viewableSides($task)) > 1 ? Side::Client->value : '';
    }

    /**
     * The task as the viewer may see it right now, or null once it is hidden from them or deleted.
     */
    #[Computed]
    public function current(): ?Task
    {
        return Task::query()
            ->visibleTo($this->viewer())
            ->with(['project', 'taskList', 'tags', 'assignees' => fn ($query) => $query->orderBy('name')])
            ->whereKey($this->task->getKey())
            ->first();
    }

    /**
     * What the viewer may change on the task.
     *
     * @return array{title: bool, status: bool, complete: bool, priority: bool, dueOn: bool, estimate: bool, tags: bool, assignees: bool, hiddenFlags: bool, delete: bool}
     */
    #[Computed]
    public function permissions(): array
    {
        $task = $this->current;

        if ($task === null) {
            return array_fill_keys(
                ['title', 'status', 'complete', 'priority', 'dueOn', 'estimate', 'tags', 'assignees', 'hiddenFlags', 'delete'],
                false,
            );
        }

        $canChange = fn (string $field): bool => Gate::allows('updateField', [$task, $field]);

        return [
            'title' => $canChange('title'),
            'status' => $this->statusOptions !== [],
            'complete' => $canChange('status') && Gate::allows('updateStatus', [$task, TaskStatus::Completed]),
            'priority' => $canChange('priority'),
            'dueOn' => $canChange('due_on'),
            'estimate' => $canChange('estimated_minutes'),
            'tags' => Gate::allows('manageTags', $task),
            'assignees' => Gate::allows('assign', $task),
            'hiddenFlags' => Gate::allows('setHiddenFlags', $task),
            'delete' => Gate::allows('delete', $task),
        ];
    }

    /**
     * The statuses the viewer may move the task to, or none when they can't change its status.
     *
     * @return list<TaskStatus>
     */
    #[Computed]
    public function statusOptions(): array
    {
        $task = $this->current;

        if ($task === null || Gate::denies('updateField', [$task, 'status'])) {
            return [];
        }

        return array_values(array_filter(
            TaskStatus::cases(),
            fn (TaskStatus $status): bool => Gate::allows('updateStatus', [$task, $status]),
        ));
    }

    /**
     * The sides whose description the viewer may read: both for admins, their own side for everyone else.
     *
     * @return list<Side>
     */
    #[Computed]
    public function descriptionSides(): array
    {
        return $this->current === null ? [] : $this->viewableSides($this->current);
    }

    /**
     * The sides whose description the viewer may edit.
     *
     * @return list<Side>
     */
    #[Computed]
    public function editableSides(): array
    {
        $task = $this->current;

        return array_values(array_filter(
            $this->descriptionSides,
            fn (Side $side): bool => $task !== null && Gate::allows('updateField', [$task, $side->descriptionColumn()]),
        ));
    }

    /**
     * The task's assignees the viewer may see: clients never see subcontractors and vice versa.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function visibleAssignees(): Collection
    {
        $viewer = $this->viewer();

        return ($this->current?->assignees ?? new Collection)
            ->filter(fn (User $assignee): bool => $viewer->canSee($assignee))
            ->values();
    }

    /**
     * The people the task can be assigned to: active users who can view the task and whom the viewer may see.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function assignableUsers(): Collection
    {
        $task = $this->current;

        if ($task === null || ! $this->permissions['assignees']) {
            return new Collection;
        }

        return app(AssignableUsers::class)->for($task, $this->viewer());
    }

    /**
     * The tags the viewer may use (Tag::usableBy), for viewers who may manage the task's tags.
     *
     * @return Collection<int, Tag>
     */
    #[Computed]
    public function tags(): Collection
    {
        return $this->permissions['tags'] ? Tag::query()->usableBy($this->viewer())->orderBy('name')->get() : new Collection;
    }

    public function updatedTitle(): void
    {
        $task = $this->saveFields(['title' => $this->title]);

        $this->title = $task->title;
    }

    public function updatedStatus(): void
    {
        $task = $this->saveFields(['status' => $this->status]);

        $this->status = $task->status->value;
    }

    /**
     * Mark the task completed, or reopen a completed task.
     */
    public function toggleCompleted(): void
    {
        $to = $this->visibleTask()->status === TaskStatus::Completed ? TaskStatus::NotStarted : TaskStatus::Completed;

        $task = $this->saveFields(['status' => $to->value]);

        $this->status = $task->status->value;
    }

    public function updatedPriority(): void
    {
        $task = $this->saveFields(['priority' => (int) $this->priority]);

        $this->priority = (string) $task->priority->value;
    }

    public function updatedDueOn(): void
    {
        $task = $this->withErrorsOn('dueOn', fn (): Task => $this->saveFields(['due_on' => blank($this->dueOn) ? null : $this->dueOn]));

        $this->dueOn = $task->due_on?->format('Y-m-d');
    }

    public function updatedEstimateHours(): void
    {
        $this->saveEstimate();
    }

    public function updatedEstimateMinutes(): void
    {
        $this->saveEstimate();
    }

    public function updatedTagIds(): void
    {
        $task = $this->visibleTask();

        $result = $this->withErrorsOn('tagIds', fn (): array => app(SyncTaskTags::class)->handle($this->viewer(), $task, $this->tagIds));

        $this->tagIds = $this->tagIdsOf($task);

        if ($result['attached'] !== [] || $result['detached'] !== []) {
            $this->taskWasUpdated($task);
        }
    }

    public function updatedAssigneeIds(): void
    {
        $task = $this->visibleTask();

        try {
            $result = app(SyncTaskAssignees::class)->handle($this->viewer(), $task, $this->assigneeIds);
        } catch (ValidationException $exception) {
            $this->assigneeIds = $this->assigneeIdsOf($task);

            throw ValidationException::withMessages(['assigneeIds' => $exception->validator->errors()->all()]);
        }

        $this->assigneeIds = $this->assigneeIdsOf($task);

        if ($result['attached'] !== [] || $result['detached'] !== []) {
            $this->taskWasUpdated($task);
        }
    }

    public function updatedHiddenFrom(): void
    {
        $changes = [];

        foreach ($this->hiddenFrom as $side => $hidden) {
            $changes[(Side::tryFrom((string) $side) ?? abort(404))->hiddenFlagColumn()] = (bool) $hidden;
        }

        $task = $this->saveFields($changes);

        $this->hiddenFrom = $this->hiddenFlagsOf($task);
        $this->assigneeIds = $this->assigneeIdsOf($task);
    }

    /**
     * Start editing one side's description. The other side's description does not exist for clients and
     * subcontractors (404).
     */
    public function editDescription(string $side): void
    {
        $side = Side::tryFrom($side) ?? abort(404);
        $task = $this->visibleTask();

        Gate::authorize('viewSide', [$task, $side]);
        Gate::authorize('updateField', [$task, $side->descriptionColumn()]);

        $this->resetValidation('descriptionDraft');
        $this->editingSide = $side->value;
        $this->descriptionDraft = (string) $task->descriptionFor($side);

        if ($this->descriptionTab !== '') {
            $this->descriptionTab = $side->value;
        }
    }

    public function saveDescription(): void
    {
        $side = Side::tryFrom((string) $this->editingSide) ?? abort(404);

        $this->withErrorsOn('descriptionDraft', fn (): Task => $this->saveFields([$side->descriptionColumn() => $this->descriptionDraft]));

        $this->cancelDescription();
    }

    public function cancelDescription(): void
    {
        $this->resetValidation('descriptionDraft');
        $this->reset('editingSide', 'descriptionDraft');
    }

    public function deleteTask(): void
    {
        $task = $this->visibleTask();

        app(DeleteTask::class)->handle($this->viewer(), $task);

        $this->forgetComputed();
        $this->dispatch('task-updated', taskId: $task->id);
        $this->dispatch('task-deleted', taskId: $task->id);
    }

    /**
     * Save task fields through UpdateTask, announcing the change when something actually changed.
     *
     * @param  array<string, mixed>  $changes
     */
    private function saveFields(array $changes): Task
    {
        $task = $this->visibleTask();

        $diff = app(UpdateTask::class)->handle($this->viewer(), $task, $changes);

        if ($diff !== []) {
            $this->taskWasUpdated($task);
        }

        return $task;
    }

    private function saveEstimate(): void
    {
        $this->validate([
            'estimateHours' => ['nullable', 'integer', 'min:0', 'max:16000'],
            'estimateMinutes' => ['nullable', 'integer', 'min:0', 'max:59'],
        ]);

        $hours = trim($this->estimateHours);
        $minutes = trim($this->estimateMinutes);
        $estimate = $hours === '' && $minutes === '' ? null : (int) $hours * 60 + (int) $minutes;

        $task = $this->withErrorsOn('estimateHours', fn (): Task => $this->saveFields(['estimated_minutes' => $estimate]));

        $this->fillEstimate($task);
    }

    private function taskWasUpdated(Task $task): void
    {
        $this->task = $task;
        $this->forgetComputed();

        $this->dispatch('task-updated', taskId: $task->id);
    }

    private function forgetComputed(): void
    {
        unset(
            $this->current,
            $this->permissions,
            $this->statusOptions,
            $this->descriptionSides,
            $this->editableSides,
            $this->visibleAssignees,
            $this->assignableUsers,
            $this->tags,
        );
    }

    /**
     * Re-query the task through the viewer's visibility; a hidden or deleted task is a 404.
     */
    private function visibleTask(): Task
    {
        $task = Task::query()->visibleTo($this->viewer())->whereKey($this->task->getKey())->firstOrFail();

        Gate::authorize('view', $task);

        return $task;
    }

    private function viewer(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function fillFields(Task $task): void
    {
        $this->title = $task->title;
        $this->status = $task->status->value;
        $this->priority = (string) $task->priority->value;
        $this->dueOn = $task->due_on?->format('Y-m-d');
        $this->fillEstimate($task);
        $this->tagIds = Gate::allows('manageTags', $task) ? $this->tagIdsOf($task) : [];
        $this->assigneeIds = $this->assigneeIdsOf($task);
        $this->hiddenFrom = $this->hiddenFlagsOf($task);
    }

    private function fillEstimate(Task $task): void
    {
        $minutes = $task->estimated_minutes;

        $this->estimateHours = $minutes === null ? '' : (string) intdiv($minutes, 60);
        $this->estimateMinutes = $minutes === null ? '' : (string) ($minutes % 60);
    }

    /**
     * @return list<string>
     */
    private function tagIdsOf(Task $task): array
    {
        return $task->tags()->orderBy('name')->pluck('tags.id')->map(fn (mixed $id): string => (string) $id)->values()->all();
    }

    /**
     * The ids of the assignees the viewer can see, only for viewers who may assign the task. The others never reach a
     * client's or subcontractor's snapshot, and SyncTaskAssignees keeps them assigned.
     *
     * @return list<string>
     */
    private function assigneeIdsOf(Task $task): array
    {
        if (Gate::denies('assign', $task)) {
            return [];
        }

        $viewer = $this->viewer();

        return $task->assignees()->orderBy('name')->get()
            ->filter(fn (User $assignee): bool => $viewer->canSee($assignee))
            ->map(fn (User $assignee): string => (string) $assignee->id)
            ->values()
            ->all();
    }

    /**
     * The hidden flags keyed by side value, only for viewers who may change them.
     *
     * @return array<string, bool>
     */
    private function hiddenFlagsOf(Task $task): array
    {
        if (Gate::denies('setHiddenFlags', $task)) {
            return [];
        }

        $flags = [];

        foreach (Side::cases() as $side) {
            $flags[$side->value] = (bool) $task->getAttribute($side->hiddenFlagColumn());
        }

        return $flags;
    }

    /**
     * @return list<Side>
     */
    private function viewableSides(Task $task): array
    {
        return array_values(array_filter(
            Side::cases(),
            fn (Side $side): bool => Gate::allows('viewSide', [$task, $side]),
        ));
    }

    /**
     * Run an action, moving its validation errors onto one of this component's properties.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $callback
     * @return TResult
     */
    private function withErrorsOn(string $property, \Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages([$property => $exception->validator->errors()->all()]);
        }
    }
};
?>

@php
    $task = $this->current;
@endphp

<div class="space-y-8" data-test="task-detail">
    @if ($task === null)
        <div class="flex items-start justify-between gap-4">
            <flux:text>{{ __('This task is no longer available.') }}</flux:text>

            <flux:modal.close>
                <flux:button variant="ghost" size="sm" icon="x-mark" :aria-label="__('Close')" />
            </flux:modal.close>
        </div>
    @else
        @php
            $can = $this->permissions;
            $taskUrl = route('projects.tasks.show', [$task->project, $task]);
            $isCompleted = $task->status === TaskStatus::Completed;
            $isOverdue = $task->isOverdueFor(auth()->user());
        @endphp

        <header class="space-y-4">
            <div class="flex items-center justify-between gap-4">
                {{-- The top bar is inert while the flyout is open, so the flyout carries its own switcher. --}}
                <div class="min-w-0 flex-1" data-test="task-detail-breadcrumbs">
                    <livewire:navigation.breadcrumbs :project="$task->project" :task="$task" :wire:key="'task-breadcrumbs-'.$task->id" />
                </div>

                <div class="flex shrink-0 items-center gap-1">
                    <flux:button
                        variant="ghost"
                        size="sm"
                        square
                        icon="link"
                        :tooltip="__('Copy link')"
                        :aria-label="__('Copy link')"
                        x-on:click="navigator.clipboard?.writeText({{ Js::from($taskUrl) }}); $flux.toast({ text: {{ Js::from(__('Link copied.')) }}, duration: 2000 })"
                    />

                    <flux:button
                        variant="ghost"
                        size="sm"
                        square
                        icon="arrow-top-right-on-square"
                        :href="$taskUrl"
                        target="_blank"
                        :tooltip="__('Open in a new tab')"
                        :aria-label="__('Open in a new tab')"
                    />

                    @if ($can['delete'])
                        <flux:dropdown position="bottom" align="end">
                            <flux:button variant="ghost" size="sm" square icon="ellipsis-horizontal" :aria-label="__('More actions')" />

                            <flux:menu>
                                <flux:menu.item variant="danger" icon="trash" x-on:click="$flux.modal('delete-task').show()">
                                    {{ __('Delete task') }}
                                </flux:menu.item>
                            </flux:menu>
                        </flux:dropdown>
                    @endif

                    <flux:modal.close>
                        <flux:button variant="ghost" size="sm" square icon="x-mark" :aria-label="__('Close')" />
                    </flux:modal.close>
                </div>
            </div>

            <div class="flex items-start gap-2">
                @if ($can['complete'])
                    <flux:button
                        variant="ghost"
                        square
                        icon="check-circle"
                        :icon:variant="$isCompleted ? 'solid' : 'outline'"
                        wire:click="toggleCompleted"
                        :class="$isCompleted ? 'shrink-0 text-green-600! dark:text-green-400!' : 'shrink-0 text-zinc-400!'"
                        :aria-label="$isCompleted ? __('Reopen task') : __('Mark task completed')"
                        :aria-pressed="$isCompleted ? 'true' : 'false'"
                        data-test="task-complete-toggle"
                    />
                @endif

                <div class="min-w-0 flex-1">
                    @if ($can['title'])
                        <flux:input
                            wire:model.live.blur="title"
                            x-on:keydown.enter.prevent="$el.blur()"
                            :aria-label="__('Title')"
                            class:input="text-lg! font-semibold! sm:text-xl!"
                        />

                        <flux:error name="title" />
                    @else
                        <flux:heading size="xl" level="2" class="break-words">{{ $task->title }}</flux:heading>
                    @endif
                </div>
            </div>
        </header>

        <div class="flex flex-col gap-8 lg:flex-row">
            <div class="order-2 min-w-0 flex-1 space-y-10 lg:order-1">
                @php
                    $sides = $this->descriptionSides;
                    $editableSides = $this->editableSides;
                @endphp

                @if (count($sides) > 1)
                    <flux:tab.group>
                        <flux:tabs wire:model="descriptionTab">
                            @foreach ($sides as $side)
                                <flux:tab :name="$side->value" :selected="$descriptionTab === $side->value" wire:key="description-tab-{{ $side->value }}">
                                    {{ $side->label() }}
                                </flux:tab>
                            @endforeach
                        </flux:tabs>

                        @foreach ($sides as $side)
                            <flux:tab.panel :name="$side->value" :selected="$descriptionTab === $side->value" class="pt-4!">
                                <x-tasks.description
                                    :side="$side"
                                    :html="$task->descriptionFor($side)"
                                    :editing="$editingSide === $side->value"
                                    :editable="in_array($side, $editableSides, true)"
                                />
                            </flux:tab.panel>
                        @endforeach
                    </flux:tab.group>
                @elseif (count($sides) === 1)
                    <section class="space-y-3">
                        <flux:heading size="lg" level="3">{{ __('Description') }}</flux:heading>

                        <x-tasks.description
                            :side="$sides[0]"
                            :html="$task->descriptionFor($sides[0])"
                            :editing="$editingSide === $sides[0]->value"
                            :editable="in_array($sides[0], $editableSides, true)"
                        />
                    </section>
                @endif

                <livewire:attachments.task-files :task="$task" :wire:key="'task-files-'.$task->id" />

                <livewire:comments.thread :task="$task" :wire:key="'task-comments-'.$task->id" />

                <livewire:tasks.history :task="$task" :wire:key="'task-history-'.$task->id" />
            </div>

            <aside class="order-1 shrink-0 space-y-8 lg:order-2 lg:w-80" aria-label="{{ __('Task details') }}">
                <dl class="grid grid-cols-[6rem_minmax(0,1fr)] items-center gap-x-4 gap-y-4 text-sm" data-test="task-fields">
                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Assignees') }}</dt>
                    <dd class="min-w-0" data-test="task-assignees">
                        @if ($can['assignees'])
                            <flux:pillbox wire:model.live="assigneeIds" multiple searchable :placeholder="__('Assign people…')" :aria-label="__('Assignees')">
                                @foreach ($this->assignableUsers as $user)
                                    <flux:pillbox.option :value="(string) $user->id" wire:key="assignee-option-{{ $user->id }}">{{ $user->name }}</flux:pillbox.option>
                                @endforeach
                            </flux:pillbox>

                            <flux:error name="assigneeIds" />
                        @elseif ($this->visibleAssignees->isEmpty())
                            <span class="text-zinc-400 dark:text-zinc-500">{{ __('Nobody') }}</span>
                        @else
                            <div class="flex flex-col gap-1.5">
                                @foreach ($this->visibleAssignees as $assignee)
                                    <x-user-chip :user="$assignee" :viewer="auth()->user()" wire:key="assignee-{{ $assignee->id }}" />
                                @endforeach
                            </div>
                        @endif
                    </dd>

                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Due date') }}</dt>
                    <dd
                        @class([
                            'min-w-0',
                            '[&_[data-flux-date-picker-button]>svg]:text-red-500! [&_ui-selected-date]:font-medium [&_ui-selected-date]:text-red-600! dark:[&_ui-selected-date]:text-red-400!' => $isOverdue,
                        ])
                        data-test="task-due-on"
                        @if ($isOverdue) data-overdue @endif
                    >
                        @if ($can['dueOn'])
                            <flux:date-picker wire:model.live="dueOn" clearable :placeholder="__('No due date')" :aria-label="$isOverdue ? __('Due date (overdue)') : __('Due date')" />

                            <flux:error name="dueOn" />
                        @elseif ($task->due_on)
                            <span @class(['font-medium text-red-600 dark:text-red-400' => $isOverdue, 'text-zinc-800 dark:text-white' => ! $isOverdue])>
                                {{ $task->due_on->format('M j, Y') }}
                                @if ($isOverdue)
                                    <span class="sr-only">{{ __('(overdue)') }}</span>
                                @endif
                            </span>
                        @else
                            <span class="text-zinc-400 dark:text-zinc-500">{{ __('None') }}</span>
                        @endif
                    </dd>

                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Status') }}</dt>
                    <dd class="min-w-0">
                        @if ($can['status'])
                            <flux:select wire:model.live="status" :aria-label="__('Status')" data-test="task-status">
                                @foreach ($this->statusOptions as $option)
                                    <flux:select.option :value="$option->value" wire:key="status-{{ $option->value }}">{{ $option->label() }}</flux:select.option>
                                @endforeach
                            </flux:select>

                            <flux:error name="status" />
                        @else
                            <flux:badge size="sm" :color="$task->status->color()">{{ $task->status->label() }}</flux:badge>
                        @endif
                    </dd>

                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Priority') }}</dt>
                    <dd class="min-w-0">
                        @if ($can['priority'])
                            <flux:select wire:model.live="priority" :aria-label="__('Priority')">
                                @foreach (TaskPriority::cases() as $option)
                                    <flux:select.option :value="(string) $option->value" wire:key="priority-{{ $option->value }}">{{ $option->label() }}</flux:select.option>
                                @endforeach
                            </flux:select>

                            <flux:error name="priority" />
                        @else
                            <flux:badge size="sm" :color="$task->priority->color()">{{ $task->priority->label() }}</flux:badge>
                        @endif
                    </dd>

                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Estimate') }}</dt>
                    <dd class="min-w-0">
                        @if ($can['estimate'])
                            <div class="flex items-center gap-2">
                                <flux:input.group>
                                    <flux:input type="number" min="0" inputmode="numeric" wire:model.live.blur="estimateHours" placeholder="0" :aria-label="__('Estimated hours')" class:input="no-spinners" />
                                    <flux:input.group.suffix class="px-3!">{{ __('h') }}</flux:input.group.suffix>
                                </flux:input.group>

                                <flux:input.group>
                                    <flux:input type="number" min="0" max="59" inputmode="numeric" wire:model.live.blur="estimateMinutes" placeholder="0" :aria-label="__('Estimated minutes')" class:input="no-spinners" />
                                    <flux:input.group.suffix class="px-3!">{{ __('m') }}</flux:input.group.suffix>
                                </flux:input.group>
                            </div>

                            <flux:error name="estimateHours" />
                            <flux:error name="estimateMinutes" />
                        @elseif ($task->estimated_minutes)
                            <span class="text-zinc-800 dark:text-white">{{ CarbonInterval::minutes($task->estimated_minutes)->cascade()->forHumans(['short' => true]) }}</span>
                        @else
                            <span class="text-zinc-400 dark:text-zinc-500">{{ __('None') }}</span>
                        @endif
                    </dd>

                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Tags') }}</dt>
                    <dd class="min-w-0">
                        @if ($can['tags'])
                            <flux:pillbox wire:model.live="tagIds" multiple searchable :placeholder="__('Add tags…')" :aria-label="__('Tags')">
                                @foreach ($this->tags as $tag)
                                    <flux:pillbox.option :value="(string) $tag->id" wire:key="tag-option-{{ $tag->id }}">{{ $tag->name }}</flux:pillbox.option>
                                @endforeach
                            </flux:pillbox>

                            <flux:error name="tagIds" />
                        @elseif ($task->tags->isEmpty())
                            <span class="text-zinc-400 dark:text-zinc-500">{{ __('None') }}</span>
                        @else
                            <div class="flex flex-wrap gap-1.5">
                                @foreach ($task->tags as $tag)
                                    <flux:badge size="sm" :color="$tag->color" wire:key="tag-{{ $tag->id }}">{{ $tag->name }}</flux:badge>
                                @endforeach
                            </div>
                        @endif
                    </dd>
                </dl>

                @if ($can['hiddenFlags'])
                    <flux:fieldset class="space-y-3" data-test="task-visibility">
                        <flux:legend class="text-sm!">{{ __('Visibility') }}</flux:legend>

                        @foreach (Side::cases() as $side)
                            <flux:switch
                                wire:model.live="hiddenFrom.{{ $side->value }}"
                                :label="$side === Side::Client ? __('Hidden from clients') : __('Hidden from subcontractors')"
                                align="left"
                                wire:key="hidden-from-{{ $side->value }}"
                            />
                        @endforeach
                    </flux:fieldset>
                @endif

                <livewire:time.task-timer :task="$task" :wire:key="'task-timer-'.$task->id" />
            </aside>
        </div>

        @if ($can['delete'])
            <flux:modal name="delete-task" class="md:w-96">
                <div class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ __('Delete this task?') }}</flux:heading>

                        <flux:text class="mt-2">{{ __('“:title” moves to the trash with its comments, files and time.', ['title' => $task->title]) }}</flux:text>
                    </div>

                    <div class="flex gap-2">
                        <flux:spacer />

                        <flux:modal.close>
                            <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>

                        <flux:modal.close>
                            <flux:button variant="danger" wire:click="deleteTask" data-test="confirm-delete-task">{{ __('Delete task') }}</flux:button>
                        </flux:modal.close>
                    </div>
                </div>
            </flux:modal>
        @endif
    @endif
</div>
