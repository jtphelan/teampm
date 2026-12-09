<?php

use App\Actions\Notebooks\CreateNotebook;
use App\Enums\AttachmentAudience;
use App\Models\Notebook;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Component;

/*
 * A project's notebooks the viewer may read (through Notebook::visibleTo), by title. Admins create notebooks for an
 * audience: a side, both sides, or admins only.
 */
new class extends Component
{
    public Project $project;

    public string $newTitle = '';

    /**
     * The audience the admin picked for the new notebook. There is no default, so admins always pick one.
     */
    public string $newAudience = '';

    public function mount(Project $project): void
    {
        Gate::authorize('view', $project);

        $this->project = $project;
    }

    public function render(): View
    {
        return $this->view()->title(__('Notebooks').' - '.$this->project->name);
    }

    /**
     * @return Collection<int, Notebook>
     */
    #[Computed]
    public function notebooks(): Collection
    {
        return Notebook::query()
            ->visibleTo($this->viewer())
            ->where('project_id', $this->project->getKey())
            ->with(['author', 'updatedBy'])
            ->orderBy('title')
            ->orderBy('id')
            ->get();
    }

    /**
     * Whether the viewer writes notebooks: admins only.
     */
    #[Computed]
    public function canManage(): bool
    {
        return Gate::allows('create', [Notebook::class, $this->project]);
    }

    /**
     * Create an empty notebook and open it for editing.
     */
    public function createNotebook(): void
    {
        $notebook = app(CreateNotebook::class)->handle($this->viewer(), $this->visibleProject(), [
            'title' => $this->newTitle,
            'body' => '',
            'audience' => $this->newAudience,
        ]);

        $this->redirectRoute('projects.notebooks.show', ['project' => $this->project, 'notebook' => $notebook, 'edit' => 1], navigate: true);
    }

    /**
     * Re-query the project through the viewer's visibility; one they can no longer see is a 404.
     */
    private function visibleProject(): Project
    {
        $project = Project::query()->visibleTo($this->viewer())->whereKey($this->project->getKey())->firstOrFail();

        Gate::authorize('view', $project);

        return $project;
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
    <livewire:navigation.breadcrumbs :project="$project" section="notebooks" wire:key="page-breadcrumbs" />
</x-slot:breadcrumbs>

<div class="mx-auto max-w-4xl space-y-8">
    @php
        $viewer = auth()->user();
        $canManage = $this->canManage;
        $notebooks = $this->notebooks;
    @endphp

    <div class="flex flex-wrap items-center justify-between gap-4">
        <div class="min-w-0">
            <flux:heading size="xl" level="1">{{ __('Notebooks') }}</flux:heading>
            <flux:subheading>{{ $project->name }}</flux:subheading>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('projects.show', $project)" wire:navigate>{{ __('Back to project') }}</flux:button>

            @if ($canManage)
                <flux:modal.trigger name="create-notebook">
                    <flux:button size="sm" variant="primary" icon="plus" data-test="new-notebook">{{ __('New notebook') }}</flux:button>
                </flux:modal.trigger>
            @endif
        </div>
    </div>

    @if ($notebooks->isEmpty())
        <flux:text data-test="notebooks-empty">{{ __('No notebooks yet.') }}</flux:text>
    @else
        <div class="divide-y divide-zinc-200 rounded-lg border border-zinc-200 dark:divide-white/10 dark:border-white/10" data-test="notebook-list">
            @foreach ($notebooks as $notebook)
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3" wire:key="notebook-{{ $notebook->id }}" data-notebook="{{ $notebook->id }}">
                    <flux:icon.book-open variant="mini" class="shrink-0 text-zinc-400" />

                    <div class="min-w-0 flex-1">
                        <flux:link :href="route('projects.notebooks.show', [$project, $notebook])" wire:navigate variant="ghost" class="block truncate font-medium">{{ $notebook->title }}</flux:link>

                        <div class="flex flex-wrap items-center gap-x-1.5 text-xs text-zinc-500 dark:text-zinc-400">
                            <x-user-chip :user="$notebook->updatedBy ?? $notebook->author" :viewer="$viewer" size="xs" class="[&_span]:text-xs!" />

                            @if ($notebook->updated_at)
                                <span aria-hidden="true">·</span>
                                <time datetime="{{ $notebook->updated_at->toIso8601String() }}">{{ $notebook->updated_at->setTimezone($viewer->timezone)->format('M j, Y') }}</time>
                            @endif
                        </div>
                    </div>

                    @if ($canManage)
                        <x-audience-badge :audience="$notebook->audience" />
                    @endif
                </div>
            @endforeach
        </div>
    @endif

    @if ($canManage)
        <flux:modal name="create-notebook" class="md:w-[28rem]">
            <form wire:submit="createNotebook" class="space-y-6">
                <flux:heading size="lg">{{ __('New notebook') }}</flux:heading>

                <flux:field>
                    <flux:label>{{ __('Title') }}</flux:label>
                    <flux:input wire:model="newTitle" required data-test="new-notebook-title" />
                    <flux:error name="title" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Visible to') }}</flux:label>

                    <flux:radio.group wire:model="newAudience" data-test="new-notebook-audience">
                        @foreach (AttachmentAudience::cases() as $option)
                            <flux:radio :value="$option->value" :label="$option->label()" wire:key="new-notebook-audience-{{ $option->value }}" />
                        @endforeach
                    </flux:radio.group>

                    <flux:error name="audience" />
                </flux:field>

                <div class="flex gap-2">
                    <flux:spacer />

                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button type="submit" variant="primary" data-test="create-notebook">{{ __('Create') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    @endif
</div>
