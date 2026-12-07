<?php

use App\Actions\Tasks\CreateTask;
use App\Enums\Side;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/*
 * The New task modal. A list's + button dispatches new-task {listId}, which opens it for that list.
 *
 * Which fields show comes from CreateTask (creatableFields, creatableStatuses and assignableUsers), which also ignores
 * any field the viewer may not set, so the form and the action can't disagree. Admins write both descriptions, with a
 * Client | Subcontractor toggle switching between them; clients and subcontractors only get their own side's. Public
 * properties hold the locked list id and the form fields, which start empty, so nothing from the other side reaches a
 * client's or subcontractor's snapshot. Saving re-queries the list through visibleTo and dispatches task-updated.
 */
new class extends Component
{
    public Project $project;

    #[Locked]
    public ?int $listId = null;

    public string $title = '';

    public string $clientDescription = '';

    public string $subcontractorDescription = '';

    public string $status = 'not_started';

    public string $priority = '2';

    public ?string $dueOn = null;

    /**
     * @var list<string>
     */
    public array $assigneeIds = [];

    /**
     * @var list<string>
     */
    public array $tagIds = [];

    public bool $hiddenFromClients = false;

    public bool $hiddenFromSubcontractors = false;

    public function mount(Project $project): void
    {
        Gate::authorize('view', $project);

        $this->project = $project;
    }

    /**
     * Open an empty form for one of the project's lists. A list the viewer can't see is a 404.
     */
    #[On('new-task')]
    public function start(int $listId): void
    {
        $list = $this->visibleList($listId);

        Gate::authorize('create', [Task::class, $this->project]);

        $this->resetForm();
        $this->listId = $list->id;
        $this->modal('new-task')->show();
    }

    /**
     * The list the task goes into, as the viewer may see it right now.
     */
    #[Computed]
    public function list(): ?TaskList
    {
        return $this->listId === null
            ? null
            : $this->project->taskLists()->visibleTo($this->viewer())->find($this->listId);
    }

    /**
     * The fields the viewer may set on a new task.
     *
     * @return list<string>
     */
    #[Computed]
    public function fields(): array
    {
        return app(CreateTask::class)->creatableFields($this->viewer());
    }

    /**
     * The sides whose description the viewer writes: both for admins, their own side for everyone else.
     *
     * @return list<Side>
     */
    #[Computed]
    public function descriptionSides(): array
    {
        $viewer = $this->viewer();

        return array_values(array_filter(
            Side::cases(),
            fn (Side $side): bool => $viewer->canSeeSide($side) && in_array($side->descriptionColumn(), $this->fields, true),
        ));
    }

    /**
     * @return list<TaskStatus>
     */
    #[Computed]
    public function statusOptions(): array
    {
        return app(CreateTask::class)->creatableStatuses($this->viewer());
    }

    /**
     * The people the viewer may assign, given the hidden flags they chose: clients never get subcontractors and
     * subcontractors never get clients.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function assignableUsers(): Collection
    {
        $list = $this->list;

        if ($list === null || ! in_array('assignees', $this->fields, true)) {
            return new Collection;
        }

        return app(CreateTask::class)->assignableUsers($this->viewer(), $list, [
            'hidden_from_clients' => $this->hiddenFromClients,
            'hidden_from_subcontractors' => $this->hiddenFromSubcontractors,
        ]);
    }

    /**
     * The existing tags the viewer may use, once the modal is open; new tags are only made on the admin Tags page.
     * Clients and subcontractors never get a tag that only tasks hidden from them carry.
     *
     * @return Collection<int, Tag>
     */
    #[Computed]
    public function tags(): Collection
    {
        return $this->list !== null && in_array('tags', $this->fields, true)
            ? Tag::query()->usableBy($this->viewer())->orderBy('name')->get()
            : new Collection;
    }

    public function updatedHiddenFromClients(): void
    {
        $this->forgetUnassignable();
    }

    public function updatedHiddenFromSubcontractors(): void
    {
        $this->forgetUnassignable();
    }

    public function save(): void
    {
        $list = $this->visibleList($this->listId ?? 0);

        $task = app(CreateTask::class)->handle($this->viewer(), $list, [
            'title' => $this->title,
            'client_description' => $this->clientDescription,
            'subcontractor_description' => $this->subcontractorDescription,
            'status' => $this->status,
            'priority' => is_numeric($this->priority) ? (int) $this->priority : $this->priority,
            'due_on' => blank($this->dueOn) ? null : $this->dueOn,
            'assignees' => $this->assigneeIds,
            'tags' => $this->tagIds,
            'hidden_from_clients' => $this->hiddenFromClients,
            'hidden_from_subcontractors' => $this->hiddenFromSubcontractors,
        ]);

        $this->resetForm();
        $this->modal('new-task')->close();
        $this->dispatch('task-updated', taskId: $task->id);

        Flux::toast(variant: 'success', text: __('Task created.'));
    }

    /**
     * Unselect anyone the chosen hidden flags would hide the task from.
     */
    private function forgetUnassignable(): void
    {
        unset($this->assignableUsers);

        $assignable = array_map(fn (int $id): string => (string) $id, $this->assignableUsers->modelKeys());

        $this->assigneeIds = array_values(array_intersect($this->assigneeIds, $assignable));
    }

    private function resetForm(): void
    {
        $this->reset(
            'listId', 'title', 'clientDescription', 'subcontractorDescription', 'status', 'priority', 'dueOn',
            'assigneeIds', 'tagIds', 'hiddenFromClients', 'hiddenFromSubcontractors',
        );
        $this->resetValidation();
    }

    private function visibleList(int $listId): TaskList
    {
        $project = Project::query()->visibleTo($this->viewer())->findOrFail($this->project->id);

        return $project->taskLists()->visibleTo($this->viewer())->findOrFail($listId);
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
    <flux:modal name="new-task" class="w-full md:w-[40rem]">
        @php
            $fields = $this->fields;
            $sides = $this->descriptionSides;
        @endphp

        {{-- Keyed by list, so each opening builds its pickers with their options instead of filling empty ones. --}}
        <form wire:submit="save" wire:key="new-task-form-{{ $listId ?? 'closed' }}" class="space-y-6" data-test="new-task-form">
            <div>
                <flux:heading size="lg">{{ __('New task') }}</flux:heading>

                @if ($this->list)
                    <flux:text class="mt-1">{{ __('In :list', ['list' => $this->list->name]) }}</flux:text>
                @endif
            </div>

            <flux:input wire:model="title" :label="__('Title')" required autofocus autocomplete="off" data-test="new-task-title" />

            @if ($sides !== [])
                <div x-data="{ side: @js($sides[0]->value) }" class="space-y-2" data-test="new-task-description">
                    <div class="flex items-center gap-3">
                        <flux:label>{{ __('Description') }}</flux:label>

                        @if (count($sides) > 1)
                            <div class="flex items-center gap-1.5 text-sm" role="group" aria-label="{{ __('Which description') }}" data-test="description-toggle">
                                @foreach ($sides as $side)
                                    @if (! $loop->first)
                                        <span class="text-zinc-300 dark:text-zinc-600" aria-hidden="true">|</span>
                                    @endif

                                    <button
                                        type="button"
                                        x-on:click="side = @js($side->value)"
                                        x-bind:aria-pressed="side === @js($side->value)"
                                        x-bind:class="side === @js($side->value)
                                            ? 'font-medium text-zinc-800 dark:text-white'
                                            : 'text-zinc-400 hover:text-zinc-600 dark:text-zinc-500 dark:hover:text-zinc-300'"
                                        class="cursor-pointer"
                                        wire:key="description-toggle-{{ $side->value }}"
                                    >{{ $side->label() }}</button>
                                @endforeach
                            </div>
                        @endif
                    </div>

                    @foreach ($sides as $side)
                        <div x-show="side === @js($side->value)" wire:key="description-{{ $side->value }}">
                            <x-rich-editor
                                :wire:model="$side === App\Enums\Side::Client ? 'clientDescription' : 'subcontractorDescription'"
                                :aria-label="__(':side description', ['side' => $side->label()])"
                            />

                            <flux:error :name="$side->descriptionColumn()" />
                        </div>
                    @endforeach
                </div>
            @endif

            @if (in_array('assignees', $fields, true))
                <flux:field>
                    <flux:label>{{ __('Assignees') }}</flux:label>

                    <flux:pillbox wire:model="assigneeIds" multiple searchable :placeholder="__('Assign people…')" data-test="new-task-assignees">
                        @foreach ($this->assignableUsers as $user)
                            <flux:pillbox.option :value="(string) $user->id" wire:key="new-task-assignee-{{ $user->id }}">{{ $user->name }}</flux:pillbox.option>
                        @endforeach
                    </flux:pillbox>

                    <flux:error name="assignees" />
                </flux:field>
            @endif

            <div class="grid gap-4 sm:grid-cols-3">
                @if (in_array('due_on', $fields, true))
                    <flux:field>
                        <flux:label>{{ __('Due date') }}</flux:label>
                        <flux:date-picker wire:model="dueOn" clearable :placeholder="__('No due date')" data-test="new-task-due-on" />
                        <flux:error name="due_on" />
                    </flux:field>
                @endif

                @if (in_array('priority', $fields, true))
                    <flux:field>
                        <flux:label>{{ __('Priority') }}</flux:label>

                        <flux:select wire:model="priority" data-test="new-task-priority">
                            @foreach (TaskPriority::cases() as $option)
                                <flux:select.option :value="(string) $option->value" wire:key="new-task-priority-{{ $option->value }}">{{ $option->label() }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:error name="priority" />
                    </flux:field>
                @endif

                @if (in_array('status', $fields, true))
                    <flux:field>
                        <flux:label>{{ __('Status') }}</flux:label>

                        <flux:select wire:model="status" data-test="new-task-status">
                            @foreach ($this->statusOptions as $option)
                                <flux:select.option :value="$option->value" wire:key="new-task-status-{{ $option->value }}">{{ $option->label() }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:error name="status" />
                    </flux:field>
                @endif
            </div>

            @if (in_array('tags', $fields, true))
                <flux:field>
                    <flux:label>{{ __('Tags') }}</flux:label>

                    <flux:pillbox wire:model="tagIds" multiple searchable :placeholder="__('Add tags…')" data-test="new-task-tags">
                        @foreach ($this->tags as $tag)
                            <flux:pillbox.option :value="(string) $tag->id" wire:key="new-task-tag-{{ $tag->id }}">{{ $tag->name }}</flux:pillbox.option>
                        @endforeach
                    </flux:pillbox>

                    <flux:error name="tags" />
                </flux:field>
            @endif

            @if (in_array('hidden_from_clients', $fields, true) || in_array('hidden_from_subcontractors', $fields, true))
                <flux:fieldset>
                    <flux:legend>{{ __('Visibility') }}</flux:legend>

                    <div class="flex flex-wrap gap-x-6 gap-y-2">
                        @if (in_array('hidden_from_clients', $fields, true))
                            <flux:checkbox wire:model.live="hiddenFromClients" :label="__('Hide from clients')" data-test="new-task-hidden-from-clients" />
                        @endif

                        @if (in_array('hidden_from_subcontractors', $fields, true))
                            <flux:checkbox wire:model.live="hiddenFromSubcontractors" :label="__('Hide from subcontractors')" data-test="new-task-hidden-from-subcontractors" />
                        @endif
                    </div>
                </flux:fieldset>
            @endif

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button type="submit" variant="primary" data-test="new-task-submit">{{ __('Create task') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
