<?php

use App\Actions\Projects\AddProjectMember;
use App\Actions\Projects\ArchiveProject;
use App\Actions\Projects\RemoveProjectMember;
use App\Actions\Projects\UpdateProject;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Project;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Component;

/*
 * Admin-only project settings: details, archiving and members. Every action re-queries the project and goes through
 * the shared actions, which authorize and enforce the membership rules.
 */
new class extends Component
{
    public Project $project;

    public string $name = '';

    public string $description = '';

    public string $companyId = '';

    public string $ownerId = '';

    public string $newMemberId = '';

    public function mount(Project $project): void
    {
        Gate::authorize('update', $project);

        $this->project = $project;
        $this->fillDetails($project);
    }

    /**
     * Active companies, plus the project's own even when it has been archived.
     *
     * @return Collection<int, Company>
     */
    #[Computed]
    public function companies(): Collection
    {
        return Company::query()
            ->where(fn (Builder $query) => $query->whereNull('archived_at')->orWhereKey($this->project->company_id))
            ->orderBy('name')
            ->get();
    }

    /**
     * Active admins, plus the current owner even when they have been deactivated.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function admins(): Collection
    {
        return User::query()
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $admins) => $admins->where('type', UserType::Admin)->whereNull('deactivated_at'))
                ->when($this->project->owner_id !== null, fn (Builder $query) => $query->orWhereKey($this->project->owner_id)))
            ->orderBy('name')
            ->get();
    }

    /**
     * The project's clients and subcontractors. Admins only have membership rows for their stars, so they are left out.
     * Each carries how many of the project's tasks they are assigned to, which removing them warns about.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function members(): Collection
    {
        return $this->project->members()
            ->where('users.type', '!=', UserType::Admin->value)
            ->withCount(['assignedTasks as project_tasks_count' => fn (Builder $tasks) => $tasks->where('tasks.project_id', $this->project->id)])
            ->orderBy('users.type')
            ->orderBy('users.name')
            ->get();
    }

    /**
     * The people who may be added: active clients of the project's company and active subcontractors.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function eligibleMembers(): Collection
    {
        return User::query()
            ->whereNull('deactivated_at')
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $clients) => $clients->where('type', UserType::Client)->where('company_id', $this->project->company_id))
                ->orWhere('type', UserType::Subcontractor))
            ->whereNotIn('id', $this->members->modelKeys())
            ->orderBy('type')
            ->orderBy('name')
            ->get();
    }

    public function save(): void
    {
        $this->project = app(UpdateProject::class)->handle($this->visibleProject(), [
            'name' => $this->name,
            'description' => $this->description,
            'company_id' => $this->companyId,
            'owner_id' => $this->ownerId === '' ? null : $this->ownerId,
        ], $this->viewer());

        $this->fillDetails($this->project);

        Flux::toast(variant: 'success', text: __('Project saved.'));
    }

    public function archive(): void
    {
        app(ArchiveProject::class)->handle($this->visibleProject(), true, $this->viewer());

        $this->project->refresh();

        Flux::toast(text: __('Project archived.'));
    }

    public function unarchive(): void
    {
        app(ArchiveProject::class)->handle($this->visibleProject(), false, $this->viewer());

        $this->project->refresh();

        Flux::toast(variant: 'success', text: __('Project restored.'));
    }

    public function addMember(): void
    {
        $member = ctype_digit($this->newMemberId) ? User::query()->find((int) $this->newMemberId) : null;

        if (! $member instanceof User) {
            throw ValidationException::withMessages(['member' => __('Choose a person to add.')]);
        }

        app(AddProjectMember::class)->handle($this->visibleProject(), $member, $this->viewer());

        $this->reset('newMemberId');
    }

    public function removeMember(int $userId): void
    {
        $project = $this->visibleProject();
        $member = $project->members()->whereKey($userId)->firstOrFail();

        app(RemoveProjectMember::class)->handle($project, $member, $this->viewer());
    }

    public function render(): View
    {
        return $this->view()->title(__('Settings').' - '.$this->project->name);
    }

    private function fillDetails(Project $project): void
    {
        $this->name = $project->name;
        $this->description = (string) $project->description;
        $this->companyId = (string) $project->company_id;
        $this->ownerId = $project->owner_id === null ? '' : (string) $project->owner_id;
    }

    private function visibleProject(): Project
    {
        return Project::query()->visibleTo($this->viewer())->findOrFail($this->project->id);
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
    <livewire:navigation.breadcrumbs :project="$project" wire:key="page-breadcrumbs" />
</x-slot:breadcrumbs>

<div class="mx-auto max-w-3xl space-y-8">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Project settings') }}</flux:heading>
            <flux:subheading>{{ $project->name }}</flux:subheading>
        </div>

        <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('projects.show', $project)" wire:navigate>{{ __('Back to project') }}</flux:button>
    </div>

    @if ($project->isArchived())
        <flux:callout icon="archive-box" color="amber" data-test="archived-callout">
            <flux:callout.heading>{{ __('This project is archived.') }}</flux:callout.heading>
            <flux:callout.text>{{ __('It is hidden from the projects list unless “Archived” is turned on.') }}</flux:callout.text>

            <x-slot name="actions">
                <flux:button size="sm" wire:click="unarchive">{{ __('Unarchive') }}</flux:button>
            </x-slot>
        </flux:callout>
    @endif

    <section class="space-y-6">
        <flux:heading size="lg" level="2">{{ __('Details') }}</flux:heading>

        <form wire:submit="save" class="space-y-6">
            <flux:field>
                <flux:label>{{ __('Name') }}</flux:label>
                <flux:input wire:model="name" required />
                <flux:error name="name" />
            </flux:field>

            <div class="grid gap-6 sm:grid-cols-2">
                <flux:field>
                    <flux:label>{{ __('Company') }}</flux:label>
                    <flux:select wire:model="companyId">
                        @foreach ($this->companies as $company)
                            <flux:select.option :value="$company->id" wire:key="company-{{ $company->id }}">{{ $company->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="company_id" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Owner') }}</flux:label>
                    <flux:select wire:model="ownerId">
                        <flux:select.option value="">{{ __('No owner') }}</flux:select.option>
                        @foreach ($this->admins as $admin)
                            <flux:select.option :value="$admin->id" wire:key="owner-{{ $admin->id }}">{{ $admin->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="owner_id" />
                </flux:field>
            </div>

            <flux:field>
                <flux:label>{{ __('Description') }}</flux:label>
                <flux:textarea wire:model="description" rows="4" />
                <flux:error name="description" />
            </flux:field>

            <div class="flex justify-end">
                <flux:button type="submit" variant="primary" data-test="save-project">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </section>

    <flux:separator />

    <section class="space-y-6" data-test="project-members">
        <div>
            <flux:heading size="lg" level="2">{{ __('Members') }}</flux:heading>
            <flux:text class="mt-1">{{ __('Admins see every project. Clients must belong to the project’s company.') }}</flux:text>
        </div>

        <form wire:submit="addMember" class="flex flex-wrap items-start gap-2">
            <flux:field class="min-w-0 flex-1">
                <flux:select wire:model="newMemberId" :placeholder="__('Choose a client or subcontractor…')" :aria-label="__('Person to add')">
                    @foreach ($this->eligibleMembers as $candidate)
                        <flux:select.option :value="$candidate->id" wire:key="candidate-{{ $candidate->id }}">{{ $candidate->name }} ({{ $candidate->type->label() }})</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:error name="member" />
            </flux:field>

            <flux:button type="submit" icon="user-plus" :disabled="$this->eligibleMembers->isEmpty()" data-test="add-member">{{ __('Add member') }}</flux:button>
        </form>

        @if ($this->members->isEmpty())
            <flux:text data-test="members-empty">{{ __('No clients or subcontractors are members yet.') }}</flux:text>
        @else
            <ul class="divide-y divide-zinc-200 rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                @foreach ($this->members as $member)
                    <li wire:key="member-{{ $member->id }}" class="flex items-center justify-between gap-4 px-4 py-3" data-member="{{ $member->id }}">
                        <div class="flex min-w-0 items-center gap-3">
                            <x-user-chip :user="$member" :viewer="auth()->user()" size="sm" />

                            <flux:badge size="sm" :color="$member->isClient() ? 'blue' : 'amber'">{{ $member->type->label() }}</flux:badge>

                            @unless ($member->isActive())
                                <flux:badge size="sm" color="zinc">{{ __('Deactivated') }}</flux:badge>
                            @endunless
                        </div>

                        <flux:button
                            size="sm"
                            variant="ghost"
                            icon="x-mark"
                            wire:click="removeMember({{ $member->id }})"
                            wire:confirm="{{ trans_choice('{0} :name isn’t assigned to any tasks in this project. Are you sure you want to remove them?|{1} :name is assigned to 1 task in this project and will be unassigned from it. Are you sure you want to proceed?|[2,*] :name is assigned to :count tasks in this project and will be unassigned from all of them. Are you sure you want to proceed?', $member->project_tasks_count, ['name' => $member->name]) }}"
                            :aria-label="__('Remove :name', ['name' => $member->name])"
                        />
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <flux:separator />

    <livewire:projects.submission-settings :project="$project" wire:key="submission-settings" />

    @unless ($project->isArchived())
        <flux:separator />

        <section class="space-y-4">
            <div>
                <flux:heading size="lg" level="2">{{ __('Archive') }}</flux:heading>
                <flux:text class="mt-1">{{ __('Archived projects stay readable but drop out of the projects list.') }}</flux:text>
            </div>

            <flux:button
                variant="danger"
                icon="archive-box"
                wire:click="archive"
                wire:confirm="{{ __('Archive this project?') }}"
                data-test="archive-project"
            >{{ __('Archive project') }}</flux:button>
        </section>
    @endunless
</div>
