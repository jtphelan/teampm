<?php

use App\Actions\Tasks\AssignableUsers;
use App\Actions\Tasks\SyncTaskAssignees;
use App\Actions\Tasks\SyncTaskTags;
use App\Actions\Tasks\TaskRowActions;
use App\Actions\Tasks\UpdateTask;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/*
 * The inline editor of the project's task list: one popover for the whole list, which resources/js/inline-editing.js
 * anchors to the row cell or toolbar button that opened it and points at one field of one task with open().
 *
 * Only that field of that task is ever rendered, so option lists (every tag, the people the task can be assigned to)
 * are loaded for the task being edited and never per row. They come from uncached computed properties and are only
 * filled for viewers who may change the field. Public properties hold the locked task id and field, and the values of
 * the one field being edited (the due date or the estimate).
 *
 * Every change re-queries the task through visibleTo and the project, goes through UpdateTask, SyncTaskTags or
 * SyncTaskAssignees (which authorize it), and dispatches task-updated {taskId}, which re-renders the list. A refused
 * change shows a toast and changes nothing; a task the viewer can't see is a 404.
 */
new class extends Component
{
    public Project $project;

    #[Locked]
    public ?int $taskId = null;

    /**
     * One of TaskRowActions::FIELDS.
     */
    #[Locked]
    public ?string $field = null;

    /**
     * Only filled while the due date is being edited.
     */
    public ?string $dueOn = null;

    /**
     * Only filled while the estimate is being edited.
     */
    public string $estimateHours = '';

    public string $estimateMinutes = '';

    public function mount(Project $project): void
    {
        Gate::authorize('view', $project);

        $this->project = $project;
    }

    /**
     * Point the editor at one field of one of this project's tasks. A task the viewer can't see is a 404, a field they
     * may not change a 403.
     */
    public function open(int $taskId, string $field): void
    {
        abort_unless(in_array($field, TaskRowActions::FIELDS, true), 404);

        $task = $this->visibleTask($taskId);

        if (! app(TaskRowActions::class)->canEdit($this->viewer(), $task, $field)) {
            throw new AuthorizationException(__('You can’t change this.'));
        }

        $this->resetValidation();
        $this->taskId = $task->id;
        $this->field = $field;
        $this->fillFields($task);
        $this->forgetComputed();
    }

    /**
     * The task being edited, as the viewer may see it right now, with what the open field shows.
     */
    #[Computed]
    public function task(): ?Task
    {
        if ($this->taskId === null) {
            return null;
        }

        $task = Task::query()
            ->visibleTo($this->viewer())
            ->whereBelongsTo($this->project)
            ->when($this->field === 'tags', fn ($query) => $query->with(['tags' => fn ($tags) => $tags->orderBy('tags.name')]))
            ->when($this->field === 'assignees', fn ($query) => $query->with(['assignees' => fn ($assignees) => $assignees->orderBy('users.name')]))
            ->find($this->taskId);

        if ($task === null || Gate::denies('view', $task)) {
            return null;
        }

        if ($task->relationLoaded('assignees')) {
            $viewer = $this->viewer();

            $task->setRelation('assignees', $task->assignees->filter(fn (User $assignee): bool => $viewer->canSee($assignee))->values());
        }

        return $task;
    }

    /**
     * Whether the viewer may (still) change the open field of the task.
     */
    #[Computed]
    public function editable(): bool
    {
        $task = $this->task;

        return $task !== null && $this->field !== null && app(TaskRowActions::class)->canEdit($this->viewer(), $task, $this->field);
    }

    /**
     * The statuses the viewer may move the task to, while the status is being edited.
     *
     * @return list<TaskStatus>
     */
    #[Computed]
    public function statusOptions(): array
    {
        $task = $this->task;

        return $task !== null && $this->field === 'status' ? app(TaskRowActions::class)->statusOptions($this->viewer(), $task) : [];
    }

    /**
     * The people the task can be assigned to, while its assignees are being edited by someone who may assign it.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function assignableUsers(): Collection
    {
        $task = $this->task;

        return $task !== null && $this->field === 'assignees' ? app(AssignableUsers::class)->for($task, $this->viewer()) : new Collection;
    }

    /**
     * The tags the viewer may use (Tag::usableBy), while the task's tags are being edited by someone who may manage
     * them.
     *
     * @return Collection<int, Tag>
     */
    #[Computed]
    public function allTags(): Collection
    {
        $task = $this->task;

        return $task !== null && $this->field === 'tags' && Gate::allows('manageTags', $task)
            ? Tag::query()->usableBy($this->viewer())->orderBy('name')->get()
            : new Collection;
    }

    public function updatedDueOn(): void
    {
        $this->saveFields(['due_on' => blank($this->dueOn) ? null : $this->dueOn]);
    }

    public function clearDueOn(): void
    {
        $this->dueOn = null;
        $this->saveFields(['due_on' => null]);
    }

    public function setPriority(int|string $priority): void
    {
        $this->saveFields(['priority' => is_numeric($priority) ? (int) $priority : $priority]);
    }

    public function setStatus(string $status): void
    {
        $this->saveFields(['status' => $status]);
    }

    /**
     * Save the estimate from its hours and minutes, both blank for none. Returns whether it was saved, so the popover
     * can close.
     */
    public function saveEstimate(): bool
    {
        $this->validate([
            'estimateHours' => ['nullable', 'integer', 'min:0', 'max:16000'],
            'estimateMinutes' => ['nullable', 'integer', 'min:0', 'max:59'],
        ]);

        $hours = trim($this->estimateHours);
        $minutes = trim($this->estimateMinutes);

        return $this->saveFields([
            'estimated_minutes' => $hours === '' && $minutes === '' ? null : (int) $hours * 60 + (int) $minutes,
        ]);
    }

    public function clearEstimate(): bool
    {
        $this->resetValidation();
        $this->estimateHours = '';
        $this->estimateMinutes = '';

        return $this->saveFields(['estimated_minutes' => null]);
    }

    public function toggleTag(int $tagId): void
    {
        $task = $this->editedTask();
        $tagIds = $this->idsOf($task->tags());

        $this->syncTags($task, in_array($tagId, $tagIds, true) ? array_diff($tagIds, [$tagId]) : [...$tagIds, $tagId]);
    }

    public function clearTags(): void
    {
        $this->syncTags($this->editedTask(), []);
    }

    /**
     * The × on a tag in a row: take the tag off that row's task. The popover isn't open on that row, so this skips
     * re-rendering it.
     */
    public function removeTag(int $taskId, int $tagId): void
    {
        $this->skipRender();

        $task = $this->visibleTask($taskId);
        $tagIds = $this->idsOf($task->tags());

        $this->syncTags($task, array_diff($tagIds, [$tagId]));
    }

    public function toggleAssignee(int $userId): void
    {
        $task = $this->editedTask();
        $viewer = $this->viewer();
        $assigneeIds = $task->assignees()->get()->filter(fn (User $assignee): bool => $viewer->canSee($assignee))->modelKeys();

        $this->syncAssignees($task, in_array($userId, $assigneeIds, true) ? array_diff($assigneeIds, [$userId]) : [...$assigneeIds, $userId]);
    }

    public function clearAssignees(): void
    {
        $this->syncAssignees($this->editedTask(), []);
    }

    /**
     * Save task fields through UpdateTask, announcing the change when something actually changed. Returns whether the
     * change was allowed and valid.
     *
     * @param  array<string, mixed>  $changes
     */
    private function saveFields(array $changes): bool
    {
        $task = $this->editedTask();

        try {
            $diff = app(UpdateTask::class)->handle($this->viewer(), $task, $changes);
        } catch (AuthorizationException|ValidationException $exception) {
            $this->fillFields($task);
            $this->refuse($exception);

            return false;
        }

        $this->fillFields($task);

        if ($diff !== []) {
            $this->taskWasUpdated($task);
        }

        return true;
    }

    /**
     * @param  array<int, int>  $tagIds
     */
    private function syncTags(Task $task, array $tagIds): void
    {
        try {
            $result = app(SyncTaskTags::class)->handle($this->viewer(), $task, array_values($tagIds));
        } catch (AuthorizationException|ValidationException $exception) {
            $this->refuse($exception);

            return;
        }

        if ($result['attached'] !== [] || $result['detached'] !== []) {
            $this->taskWasUpdated($task);
        }
    }

    /**
     * @param  array<int, int>  $userIds
     */
    private function syncAssignees(Task $task, array $userIds): void
    {
        try {
            $result = app(SyncTaskAssignees::class)->handle($this->viewer(), $task, array_values($userIds));
        } catch (AuthorizationException|ValidationException $exception) {
            $this->refuse($exception);

            return;
        }

        if ($result['attached'] !== [] || $result['detached'] !== []) {
            $this->taskWasUpdated($task);
        }
    }

    /**
     * Tell the viewer why a change was refused. A task that has disappeared from them stays a 404.
     */
    private function refuse(AuthorizationException|ValidationException $exception): void
    {
        if ($exception instanceof AuthorizationException && $exception->status() === 404) {
            throw $exception;
        }

        Flux::toast(
            variant: 'danger',
            text: $exception instanceof ValidationException
                ? (string) $exception->validator->errors()->first()
                : __('You can’t make that change.'),
        );
    }

    private function taskWasUpdated(Task $task): void
    {
        $this->forgetComputed();

        $this->dispatch('task-updated', taskId: $task->id);
    }

    private function forgetComputed(): void
    {
        unset($this->task, $this->editable, $this->statusOptions, $this->assignableUsers, $this->allTags);
    }

    /**
     * Fill the open field's values from the task; the other fields stay empty.
     */
    private function fillFields(Task $task): void
    {
        $minutes = $this->field === 'estimated_minutes' ? $task->estimated_minutes : null;

        $this->dueOn = $this->field === 'due_on' ? $task->due_on?->format('Y-m-d') : null;
        $this->estimateHours = $minutes === null ? '' : (string) intdiv($minutes, 60);
        $this->estimateMinutes = $minutes === null ? '' : (string) ($minutes % 60);
    }

    /**
     * @param  BelongsToMany<covariant \Illuminate\Database\Eloquent\Model, Task>  $relation
     * @return list<int>
     */
    private function idsOf(BelongsToMany $relation): array
    {
        return $relation->pluck($relation->getRelated()->getQualifiedKeyName())->map(fn (mixed $id): int => (int) $id)->values()->all();
    }

    /**
     * The task the editor is open on, re-queried; a task the viewer can no longer see is a 404.
     */
    private function editedTask(): Task
    {
        return $this->visibleTask($this->taskId ?? abort(404));
    }

    /**
     * One of this project's tasks, re-queried through the viewer's visibility; a hidden or deleted task is a 404.
     */
    private function visibleTask(int $taskId): Task
    {
        $project = Project::query()->visibleTo($this->viewer())->findOrFail($this->project->id);

        $task = Task::query()->visibleTo($this->viewer())->whereBelongsTo($project)->findOrFail($taskId);

        Gate::authorize('view', $task);

        return $task;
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
    $task = $this->task;
    $editable = $this->editable;
    $viewer = auth()->user();
@endphp

<div x-init="registerEditor($wire, $el)" data-test="inline-editor">
    <div
        popover="manual"
        role="dialog"
        aria-label="{{ $field !== null ? TaskRowActions::label($field) : __('Edit task') }}"
        tabindex="-1"
        x-anchor.fixed.bottom-start.offset.6="editorAnchor"
        class="inset-auto m-0 max-h-[min(28rem,calc(100dvh-2rem))] max-w-[calc(100vw-1rem)] overflow-y-auto rounded-lg border border-zinc-200 bg-white p-3 text-zinc-800 shadow-lg dark:border-zinc-600 dark:bg-zinc-700 dark:text-white"
        data-inline-editor-panel
    >
        <div wire:loading.flex wire:target="open" class="h-12 min-w-32 items-center justify-center">
            <flux:icon.loading class="size-5 text-zinc-400" />
        </div>

        <div wire:loading.remove wire:target="open">
            @if ($field === null)
                {{-- Nothing is being edited yet. --}}
            @elseif (! $editable)
                <flux:text size="sm" class="px-1">{{ $task === null ? __('This task is no longer available.') : __('You can’t change this any more.') }}</flux:text>
            @elseif ($field === 'due_on')
                <div class="space-y-2" data-test="inline-due-on">
                    <flux:calendar wire:model.live="dueOn" size="xs" x-on:change="done()" wire:key="inline-due-on-{{ $task->id }}" />

                    <div class="flex justify-end border-t border-zinc-200 pt-2 dark:border-zinc-600">
                        <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="clearDueOn" x-on:click="done()" :disabled="$task->due_on === null">{{ __('Clear') }}</flux:button>
                    </div>
                </div>
            @elseif ($field === 'estimated_minutes')
                <form
                    x-on:submit.prevent="$wire.saveEstimate().then((saved) => saved && done())"
                    class="w-64 space-y-3"
                    data-test="inline-estimate"
                >
                    <div class="flex items-center gap-2">
                        <flux:input.group>
                            <flux:input type="number" min="0" inputmode="numeric" wire:model="estimateHours" placeholder="0" :aria-label="__('Estimated hours')" class:input="no-spinners" data-autofocus />
                            <flux:input.group.suffix class="px-3!">{{ __('h') }}</flux:input.group.suffix>
                        </flux:input.group>

                        <flux:input.group>
                            <flux:input type="number" min="0" max="59" inputmode="numeric" wire:model="estimateMinutes" placeholder="0" :aria-label="__('Estimated minutes')" class:input="no-spinners" />
                            <flux:input.group.suffix class="px-3!">{{ __('m') }}</flux:input.group.suffix>
                        </flux:input.group>
                    </div>

                    <flux:error name="estimateHours" />
                    <flux:error name="estimateMinutes" />

                    <div class="flex justify-end gap-2">
                        <flux:button size="sm" variant="ghost" x-on:click="$wire.clearEstimate().then((saved) => saved && done())" :disabled="$task->estimated_minutes === null">{{ __('Clear') }}</flux:button>
                        <flux:button size="sm" variant="primary" type="submit">{{ __('Save') }}</flux:button>
                    </div>
                </form>
            @elseif ($field === 'priority' || $field === 'status')
                @php
                    $options = $field === 'priority' ? TaskPriority::cases() : $this->statusOptions;
                    $current = $field === 'priority' ? $task->priority : $task->status;
                    $setter = $field === 'priority' ? 'setPriority' : 'setStatus';
                @endphp

                <div class="-m-1 flex w-44 flex-col gap-0.5" data-inline-options data-test="inline-{{ $field }}">
                    @foreach ($options as $option)
                        <button
                            type="button"
                            x-on:click="$wire.{{ $setter }}(@js($option->value)); done()"
                            aria-pressed="{{ $option === $current ? 'true' : 'false' }}"
                            class="flex items-center justify-between gap-2 rounded-md px-2 py-1.5 text-start hover:bg-zinc-100 focus-visible:bg-zinc-100 focus-visible:outline-none dark:hover:bg-zinc-600 dark:focus-visible:bg-zinc-600"
                            wire:key="inline-{{ $field }}-{{ $option->value }}"
                        >
                            <flux:badge size="sm" :color="$option->color()">{{ $option->label() }}</flux:badge>

                            @if ($option === $current)
                                <flux:icon.check variant="mini" class="text-zinc-500 dark:text-zinc-300" />
                            @endif
                        </button>
                    @endforeach
                </div>
            @elseif ($field === 'assignees')
                @php
                    $assigneeIds = $task->assignees->modelKeys();
                    $assigneeCount = count($assigneeIds);
                @endphp

                <div class="w-72 space-y-2" x-data="inlineOptionSearch" wire:key="inline-assignees-{{ $task->id }}" data-test="inline-assignees">
                    <flux:input size="sm" icon="magnifying-glass" name="assignee-search" x-model="search" x-on:keydown.enter.prevent="pickFirst()" :placeholder="__('Search people')" :aria-label="__('Search people')" autocomplete="off" data-autofocus />

                    <div class="flex items-center gap-1 px-1 text-xs text-zinc-500 dark:text-zinc-400">
                        <span>{{ trans_choice(':count assignee|:count assignees', $assigneeCount, ['count' => $assigneeCount]) }}</span>

                        @if ($assigneeCount > 0)
                            <span aria-hidden="true">·</span>
                            <button type="button" wire:click="clearAssignees" class="font-medium text-zinc-700 hover:underline dark:text-zinc-200">{{ __('Clear') }}</button>
                        @endif
                    </div>

                    <div class="-mx-1 flex max-h-64 flex-col gap-0.5 overflow-y-auto" data-inline-options>
                        @foreach ($this->assignableUsers as $person)
                            @php
                                $isAssigned = in_array($person->id, $assigneeIds, true);
                            @endphp

                            <button
                                type="button"
                                wire:click="toggleAssignee({{ $person->id }})"
                                aria-pressed="{{ $isAssigned ? 'true' : 'false' }}"
                                data-option-label="{{ mb_strtolower($person->name) }}"
                                x-show="matches($el)"
                                class="flex items-center gap-2 rounded-md px-2 py-1.5 text-start hover:bg-zinc-100 focus-visible:bg-zinc-100 focus-visible:outline-none dark:hover:bg-zinc-600 dark:focus-visible:bg-zinc-600"
                                wire:key="inline-assignee-{{ $person->id }}"
                            >
                                <x-user-chip :user="$person" :viewer="$viewer" class="min-w-0 flex-1" />

                                @if ($isAssigned)
                                    <flux:icon.check variant="mini" class="shrink-0 text-zinc-500 dark:text-zinc-300" />
                                @endif
                            </button>
                        @endforeach

                        <flux:text size="sm" x-show="! hasMatches" class="px-2 py-1.5">{{ __('Nobody matches.') }}</flux:text>
                    </div>
                </div>
            @elseif ($field === 'tags')
                @php
                    $selectedTags = $task->tags;
                    $selectedIds = $selectedTags->modelKeys();
                    $selectedCount = count($selectedIds);
                @endphp

                <div class="w-72 space-y-3" x-data="inlineOptionSearch" wire:key="inline-tags-{{ $task->id }}" data-test="inline-tags">
                    <flux:input size="sm" icon="magnifying-glass" name="tag-search" x-model="search" x-on:keydown.enter.prevent="pickFirst()" :placeholder="__('Search tags')" :aria-label="__('Search tags')" autocomplete="off" data-autofocus />

                    <div class="flex items-center gap-1 px-1 text-xs text-zinc-500 dark:text-zinc-400">
                        <span>{{ trans_choice(':count selected tag|:count selected tags', $selectedCount, ['count' => $selectedCount]) }}</span>

                        @if ($selectedCount > 0)
                            <span aria-hidden="true">·</span>
                            <button type="button" wire:click="clearTags" class="font-medium text-zinc-700 hover:underline dark:text-zinc-200">{{ __('Clear') }}</button>
                        @endif
                    </div>

                    @if ($selectedCount > 0)
                        <div class="flex flex-wrap gap-1.5" data-test="inline-selected-tags">
                            @foreach ($selectedTags as $tag)
                                <flux:badge size="sm" :color="$tag->color" wire:key="inline-selected-tag-{{ $tag->id }}">
                                    {{ $tag->name }}
                                    <flux:badge.close wire:click="toggleTag({{ $tag->id }})" :aria-label="__('Remove :tag', ['tag' => $tag->name])" />
                                </flux:badge>
                            @endforeach
                        </div>

                        <flux:separator variant="subtle" />
                    @endif

                    <div class="flex max-h-56 flex-wrap gap-1.5 overflow-y-auto p-0.5" data-inline-options>
                        @foreach ($this->allTags as $tag)
                            @php
                                $isSelected = in_array($tag->id, $selectedIds, true);
                            @endphp

                            <flux:badge
                                as="button"
                                size="sm"
                                :color="$tag->color"
                                :icon="$isSelected ? 'check' : null"
                                wire:click="toggleTag({{ $tag->id }})"
                                aria-pressed="{{ $isSelected ? 'true' : 'false' }}"
                                data-option-label="{{ mb_strtolower($tag->name) }}"
                                x-show="matches($el)"
                                wire:key="inline-tag-{{ $tag->id }}"
                            >{{ $tag->name }}</flux:badge>
                        @endforeach

                        <flux:text size="sm" x-show="! hasMatches" class="px-1">{{ __('No tags match.') }}</flux:text>
                    </div>
                </div>
            @endif
        </div>
    </div>
</div>
