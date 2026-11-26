<?php

use App\Actions\Projects\CreateProject;
use App\Actions\Projects\ToggleProjectStar;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Projects')] class extends Component
{
    #[Url(except: '')]
    public string $search = '';

    #[Url(except: false)]
    public bool $archived = false;

    public string $newProjectName = '';

    public string $newProjectCompanyId = '';

    public string $newProjectDescription = '';

    public string $newProjectOwnerId = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', Project::class);

        if ($this->canCreateProjects) {
            $this->newProjectOwnerId = (string) $this->viewer()->id;
        }
    }

    /**
     * The projects the viewer may see, starred first, then by name. Task counts and people are scoped to the viewer:
     * only tasks they can view are counted, and only people they can see are listed.
     *
     * @return Collection<int, Project>
     */
    #[Computed]
    public function projects(): Collection
    {
        $viewer = $this->viewer();
        $search = trim($this->search);

        $projects = Project::query()
            ->visibleTo($viewer)
            ->when(
                $this->archived,
                fn (Builder $query) => $query->whereNotNull('archived_at'),
                fn (Builder $query) => $query->whereNull('archived_at'),
            )
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereLike('name', '%'.$search.'%')
                ->orWhereHas('company', fn (Builder $company) => $company->whereLike('name', '%'.$search.'%'))))
            ->with([
                'company',
                'owner',
                'members' => fn ($members) => $members
                    ->where('users.type', '!=', UserType::Admin->value)
                    ->whereNull('users.deactivated_at')
                    ->orderBy('users.name'),
            ])
            ->withCount([
                'tasks as visible_tasks_count' => fn (Builder $tasks) => $tasks->visibleTo($viewer),
                'tasks as completed_tasks_count' => fn (Builder $tasks) => $tasks->visibleTo($viewer)->where('status', TaskStatus::Completed),
            ])
            ->addSelect(['viewer_starred_at' => DB::table('project_user')
                ->select('starred_at')
                ->whereColumn('project_user.project_id', 'projects.id')
                ->where('project_user.user_id', $viewer->id)
                ->limit(1)])
            ->orderByRaw('viewer_starred_at is null')
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        return $projects->each(function (Project $project) use ($viewer): void {
            $people = (new Collection(array_filter([$project->owner])))
                ->merge($project->members)
                ->filter(fn (User $person): bool => $viewer->canSee($person))
                ->values();

            $project->setRelation('people', $people);
        });
    }

    #[Computed]
    public function canCreateProjects(): bool
    {
        return Gate::allows('create', Project::class);
    }

    /**
     * The active companies a new project may belong to (admins only).
     *
     * @return Collection<int, Company>
     */
    #[Computed]
    public function companies(): Collection
    {
        if (! $this->canCreateProjects) {
            return new Collection;
        }

        return Company::query()->whereNull('archived_at')->orderBy('name')->get();
    }

    /**
     * The active admins who may own a new project (admins only).
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function admins(): Collection
    {
        if (! $this->canCreateProjects) {
            return new Collection;
        }

        return User::query()
            ->where('type', UserType::Admin)
            ->whereNull('deactivated_at')
            ->orderBy('name')
            ->get();
    }

    public function toggleStar(int $projectId): void
    {
        $project = Project::query()->visibleTo($this->viewer())->findOrFail($projectId);

        app(ToggleProjectStar::class)->handle($project, $this->viewer());
    }

    public function createProject(): void
    {
        $project = app(CreateProject::class)->handle($this->viewer(), [
            'name' => $this->newProjectName,
            'company_id' => $this->newProjectCompanyId,
            'description' => $this->newProjectDescription,
            'owner_id' => $this->newProjectOwnerId === '' ? null : $this->newProjectOwnerId,
        ]);

        $this->reset('newProjectName', 'newProjectCompanyId', 'newProjectDescription');
        $this->modal('create-project')->close();

        $this->redirectRoute('projects.show', $project, navigate: true);
    }

    private function viewer(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
};
?>

<div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <flux:heading size="xl" level="1">{{ __('Projects') }}</flux:heading>

        @if ($this->canCreateProjects)
            <flux:modal.trigger name="create-project">
                <flux:button variant="primary" icon="plus" data-test="create-project-button">{{ __('Create project') }}</flux:button>
            </flux:modal.trigger>
        @endif
    </div>

    <div class="flex flex-wrap items-center gap-4">
        <flux:input
            wire:model.live.debounce.300ms="search"
            icon="magnifying-glass"
            :placeholder="__('Search projects…')"
            :aria-label="__('Search projects')"
            clearable
            class="max-w-sm"
        />

        <flux:switch wire:model.live="archived" :label="__('Archived')" align="left" />
    </div>

    @if ($this->projects->isEmpty())
        <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-12 text-center dark:border-zinc-600" data-test="projects-empty">
            <flux:icon.folder class="mx-auto mb-3 size-8 text-zinc-400" />

            <flux:heading>
                @if (trim($search) !== '')
                    {{ __('No projects match your search.') }}
                @elseif ($archived)
                    {{ __('There are no archived projects.') }}
                @elseif ($this->canCreateProjects)
                    {{ __('There are no projects yet.') }}
                @else
                    {{ __('You are not a member of any projects yet.') }}
                @endif
            </flux:heading>
        </div>
    @else
        <div class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
            @foreach ($this->projects as $project)
                <x-projects.card :project="$project" :viewer="auth()->user()" wire:key="project-{{ $project->id }}" />
            @endforeach
        </div>
    @endif

    @if ($this->canCreateProjects)
        <flux:modal name="create-project" class="w-full md:w-[32rem]">
            <form wire:submit="createProject" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Create project') }}</flux:heading>
                    <flux:text class="mt-2">{{ __('Add members from the project’s settings once it exists.') }}</flux:text>
                </div>

                <flux:field>
                    <flux:label>{{ __('Name') }}</flux:label>
                    <flux:input wire:model="newProjectName" required autofocus />
                    <flux:error name="name" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Company') }}</flux:label>
                    <flux:select wire:model="newProjectCompanyId" :placeholder="__('Choose a company…')">
                        @foreach ($this->companies as $company)
                            <flux:select.option :value="$company->id" wire:key="company-{{ $company->id }}">{{ $company->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="company_id" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Owner') }}</flux:label>
                    <flux:select wire:model="newProjectOwnerId" :placeholder="__('No owner')">
                        @foreach ($this->admins as $admin)
                            <flux:select.option :value="$admin->id" wire:key="owner-{{ $admin->id }}">{{ $admin->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:description>{{ __('The admin notified by default about activity on this project.') }}</flux:description>
                    <flux:error name="owner_id" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Description') }}</flux:label>
                    <flux:textarea wire:model="newProjectDescription" rows="3" />
                    <flux:error name="description" />
                </flux:field>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button type="submit" variant="primary">{{ __('Create project') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    @endif
</div>
