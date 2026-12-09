<?php

use App\Actions\Notebooks\DeleteNotebook;
use App\Actions\Notebooks\UpdateNotebook;
use App\Enums\AttachmentAudience;
use App\Models\Notebook;
use App\Models\Project;
use App\Models\User;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
 * One notebook. Everyone whose side its audience includes reads it; admins edit its title, body and audience in place
 * and delete it. The drafts are only filled while an admin edits.
 */
new class extends Component
{
    public Project $project;

    public Notebook $notebook;

    /**
     * Whether the admin is editing. Opening the page with ?edit=1 starts editing (after creating a notebook).
     */
    #[Url(as: 'edit', except: false)]
    public bool $editing = false;

    public string $title = '';

    public string $body = '';

    public string $audience = '';

    public function mount(Project $project, Notebook $notebook): void
    {
        Gate::authorize('view', $notebook);

        $this->project = $project;
        $this->notebook = $notebook;

        if ($this->editing && Gate::allows('update', $notebook)) {
            $this->fillDrafts($notebook);
        } else {
            $this->editing = false;
        }
    }

    public function render(): View
    {
        return $this->view()->title(($this->current?->title ?? __('Notebook')).' - '.$this->project->name);
    }

    /**
     * The notebook as the viewer may see it right now, or null once it is hidden from them or deleted.
     */
    #[Computed]
    public function current(): ?Notebook
    {
        return Notebook::query()
            ->visibleTo($this->viewer())
            ->where('project_id', $this->project->getKey())
            ->with(['author', 'updatedBy'])
            ->whereKey($this->notebook->getKey())
            ->first();
    }

    #[Computed]
    public function canManage(): bool
    {
        $notebook = $this->current;

        return $notebook !== null && Gate::allows('update', $notebook);
    }

    public function startEditing(): void
    {
        $notebook = $this->visibleNotebook();

        Gate::authorize('update', $notebook);

        $this->fillDrafts($notebook);
        $this->editing = true;
    }

    public function cancelEditing(): void
    {
        $this->reset('editing', 'title', 'body', 'audience');
        $this->resetValidation();
    }

    public function save(): void
    {
        app(UpdateNotebook::class)->handle($this->viewer(), $this->visibleNotebook(), [
            'title' => $this->title,
            'body' => $this->body,
            'audience' => $this->audience,
        ]);

        $this->cancelEditing();
        unset($this->current, $this->canManage);

        Flux::toast(variant: 'success', text: __('Notebook saved.'));
    }

    public function delete(): void
    {
        app(DeleteNotebook::class)->handle($this->viewer(), $this->visibleNotebook());

        Flux::toast(variant: 'success', text: __('Notebook deleted.'));

        $this->redirectRoute('projects.notebooks.index', $this->project, navigate: true);
    }

    private function fillDrafts(Notebook $notebook): void
    {
        $this->title = $notebook->title;
        $this->body = $notebook->body;
        $this->audience = $notebook->audience->value;
    }

    /**
     * Re-query the notebook through the viewer's visibility and its project; a hidden or deleted one is a 404.
     */
    private function visibleNotebook(): Notebook
    {
        $project = Project::query()->visibleTo($this->viewer())->whereKey($this->project->getKey())->firstOrFail();

        $notebook = $project->notebooks()->visibleTo($this->viewer())->whereKey($this->notebook->getKey())->firstOrFail();

        Gate::authorize('view', $notebook);

        return $notebook;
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
    <livewire:navigation.breadcrumbs :project="$project" section="notebooks" :notebook="$notebook" wire:key="page-breadcrumbs" />
</x-slot:breadcrumbs>

<div class="mx-auto max-w-4xl space-y-6">
    @php
        $viewer = auth()->user();
        $current = $this->current;
        $canManage = $this->canManage;
    @endphp

    @if ($current === null)
        <flux:callout icon="exclamation-triangle" color="amber" data-test="notebook-gone">
            <flux:callout.heading>{{ __('This notebook is no longer available.') }}</flux:callout.heading>

            <x-slot name="actions">
                <flux:button size="sm" :href="route('projects.notebooks.index', $project)" wire:navigate>{{ __('All notebooks') }}</flux:button>
            </x-slot>
        </flux:callout>
    @elseif ($editing)
        <form wire:submit="save" class="space-y-6" data-test="notebook-editor">
            <flux:field>
                <flux:label>{{ __('Title') }}</flux:label>
                <flux:input wire:model="title" required />
                <flux:error name="title" />
            </flux:field>

            <flux:field>
                <flux:label>{{ __('Visible to') }}</flux:label>

                <flux:radio.group wire:model="audience" variant="segmented" size="sm" data-test="notebook-audience">
                    @foreach (AttachmentAudience::cases() as $option)
                        <flux:radio :value="$option->value" :label="$option->label()" wire:key="notebook-audience-{{ $option->value }}" />
                    @endforeach
                </flux:radio.group>

                <flux:error name="audience" />
            </flux:field>

            <div>
                <x-rich-editor wire:model="body" :label="__('Content')" :aria-label="__('Content')" class="**:data-[slot=content]:min-h-80!" />
                <flux:error name="body" />
            </div>

            <div class="flex gap-2">
                <flux:spacer />
                <flux:button variant="ghost" wire:click="cancelEditing">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" data-test="save-notebook">{{ __('Save') }}</flux:button>
            </div>
        </form>
    @else
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0">
                <flux:heading size="xl" level="1">{{ $current->title }}</flux:heading>

                <div class="mt-1 flex flex-wrap items-center gap-x-1.5 text-sm text-zinc-500 dark:text-zinc-400">
                    <x-user-chip :user="$current->updatedBy ?? $current->author" :viewer="$viewer" size="xs" />

                    @if ($current->updated_at)
                        <span aria-hidden="true">·</span>
                        <time datetime="{{ $current->updated_at->toIso8601String() }}">{{ $current->updated_at->setTimezone($viewer->timezone)->format('M j, Y') }}</time>
                    @endif

                    @if ($canManage)
                        <x-audience-badge :audience="$current->audience" class="ms-1" />
                    @endif
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('projects.notebooks.index', $project)" wire:navigate>{{ __('All notebooks') }}</flux:button>

                @if ($canManage)
                    <flux:button size="sm" icon="pencil-square" wire:click="startEditing" data-test="edit-notebook">{{ __('Edit') }}</flux:button>

                    <flux:modal.trigger name="delete-notebook">
                        <flux:button size="sm" variant="ghost" icon="trash" :aria-label="__('Delete notebook')" data-test="delete-notebook" />
                    </flux:modal.trigger>
                @endif
            </div>
        </div>

        @if ($current->body_text === '')
            <flux:text data-test="notebook-empty">{{ __('This notebook is empty.') }}</flux:text>
        @else
            <x-rich-text :html="$current->body" data-test="notebook-body" />
        @endif

        @if ($canManage)
            <flux:modal name="delete-notebook" class="md:w-96">
                <div class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ __('Delete this notebook?') }}</flux:heading>

                        <flux:text class="mt-2">{{ __('The notebook is removed for everyone who can see it.') }}</flux:text>
                    </div>

                    <div class="flex gap-2">
                        <flux:spacer />

                        <flux:modal.close>
                            <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>

                        <flux:button variant="danger" wire:click="delete" data-test="confirm-delete-notebook">{{ __('Delete notebook') }}</flux:button>
                    </div>
                </div>
            </flux:modal>
        @endif
    @endif
</div>
