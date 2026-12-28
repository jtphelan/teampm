<?php

use App\Actions\Admin\Invitations\InviteUser;
use App\Actions\Admin\Invitations\ResendInvitation;
use App\Actions\Admin\Invitations\RevokeInvitation;
use App\Actions\Admin\People\DeactivateUser;
use App\Actions\Admin\People\ReactivateUser;
use App\Actions\Admin\People\UpdateUser;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\User;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/*
 * Admin-only. The tabs list each user type and the pending invitations. Every change goes through an action in
 * app/Actions/Admin, which authorizes and validates it; validation errors carry the action's own keys.
 *
 * Clients always belong to a company. Subcontractors may too (the firm they work through), which only helps admins
 * see who works for whom; the search matches company names as well as names and email addresses.
 */
new #[Title('People')] class extends Component
{
    use WithPagination;

    private const array TABS = ['admin', 'client', 'subcontractor', 'invitations'];

    #[Url(except: 'client')]
    public string $tab = 'client';

    #[Url(except: '')]
    public string $search = '';

    public string $inviteEmail = '';

    public string $inviteType = 'client';

    public ?string $inviteCompanyId = null;

    /** @var list<string> */
    public array $inviteProjectIds = [];

    #[Locked]
    public ?int $editingUserId = null;

    public string $editName = '';

    public string $editTimezone = '';

    public ?string $editCompanyId = null;

    #[Locked]
    public ?int $statusChangeUserId = null;

    #[Locked]
    public ?int $revokingInvitationId = null;

    public function mount(): void
    {
        Gate::authorize('viewAny', User::class);

        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'client';
        }
    }

    public function updatedTab(): void
    {
        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'client';
        }

        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /**
     * @return LengthAwarePaginator<int, User>
     */
    #[Computed]
    public function people(): LengthAwarePaginator
    {
        return User::query()
            ->with('company')
            ->where('type', UserType::tryFrom($this->tab) ?? UserType::Client)
            ->when($this->search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->whereContains('name', $this->search)
                ->orWhereContains('email', $this->search)
                ->orWhereHas('company', fn ($company) => $company->whereContains('name', $this->search))))
            ->orderByRaw('deactivated_at is not null')
            ->orderBy('name')
            ->paginate(25);
    }

    /**
     * @return LengthAwarePaginator<int, Invitation>
     */
    #[Computed]
    public function invitations(): LengthAwarePaginator
    {
        return Invitation::query()
            ->with(['company', 'invitedBy'])
            ->whereNull('accepted_at')
            ->when($this->search !== '', fn ($query) => $query->whereContains('email', $this->search))
            ->latest()
            ->paginate(25);
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function tabCounts(): array
    {
        $userCounts = User::query()->toBase()->selectRaw('type, count(*) as aggregate')->groupBy('type')->pluck('aggregate', 'type');

        return [
            'admin' => (int) ($userCounts[UserType::Admin->value] ?? 0),
            'client' => (int) ($userCounts[UserType::Client->value] ?? 0),
            'subcontractor' => (int) ($userCounts[UserType::Subcontractor->value] ?? 0),
            'invitations' => Invitation::query()->whereNull('accepted_at')->count(),
        ];
    }

    /**
     * Active companies, plus the edited person's own company when it is archived.
     *
     * @return Collection<int, Company>
     */
    #[Computed]
    public function companies(): Collection
    {
        $currentCompanyId = $this->editingUser?->company_id;

        return Company::query()
            ->where(fn ($query) => $query->whereNull('archived_at')->when($currentCompanyId, fn ($query) => $query->orWhereKey($currentCompanyId)))
            ->orderBy('name')
            ->get(['id', 'name', 'archived_at']);
    }

    /**
     * The projects the invitee may join: the chosen company's active projects for a client, every active project for a
     * subcontractor, and none for an admin, who sees every project.
     *
     * @return Collection<int, Project>
     */
    #[Computed]
    public function inviteProjects(): Collection
    {
        $type = UserType::tryFrom($this->inviteType);

        if ($type === null || $type === UserType::Admin || ($type === UserType::Client && blank($this->inviteCompanyId))) {
            return new Collection;
        }

        return Project::query()
            ->with('company:id,name')
            ->whereNull('archived_at')
            ->when($type === UserType::Client, fn ($query) => $query->where('company_id', (int) $this->inviteCompanyId))
            ->orderBy('name')
            ->get(['id', 'company_id', 'name']);
    }

    #[Computed]
    public function editingUser(): ?User
    {
        return $this->editingUserId === null ? null : User::query()->find($this->editingUserId);
    }

    #[Computed]
    public function statusChangeUser(): ?User
    {
        return $this->statusChangeUserId === null ? null : User::query()->find($this->statusChangeUserId);
    }

    #[Computed]
    public function revokingInvitation(): ?Invitation
    {
        return $this->revokingInvitationId === null ? null : Invitation::query()->find($this->revokingInvitationId);
    }

    /**
     * @return list<string>
     */
    #[Computed]
    public function timezones(): array
    {
        return DateTimeZone::listIdentifiers();
    }

    public function openInvitation(): void
    {
        Gate::authorize('create', Invitation::class);

        $this->resetErrorBag();
        $this->reset('inviteEmail', 'inviteCompanyId', 'inviteProjectIds', 'editingUserId');
        $this->inviteType = UserType::tryFrom($this->tab)?->value ?? UserType::Client->value;

        $this->modal('invite-person')->show();
    }

    public function updatedInviteType(): void
    {
        $this->reset('inviteProjectIds');

        if ($this->inviteType === UserType::Admin->value) {
            $this->reset('inviteCompanyId');
        }
    }

    /**
     * A client's projects depend on their company; a subcontractor's choice of projects doesn't.
     */
    public function updatedInviteCompanyId(): void
    {
        if ($this->inviteType === UserType::Client->value) {
            $this->reset('inviteProjectIds');
        }
    }

    public function invite(InviteUser $inviteUser): void
    {
        $type = UserType::tryFrom($this->inviteType)
            ?? throw ValidationException::withMessages(['type' => __('Choose a user type.')]);

        $invitation = $inviteUser->handle(
            Auth::user(),
            $this->inviteEmail,
            $type,
            blank($this->inviteCompanyId) ? null : Company::query()->find((int) $this->inviteCompanyId),
            $this->inviteProjectIds,
        );

        $this->reset('inviteEmail', 'inviteCompanyId', 'inviteProjectIds');
        $this->modal('invite-person')->close();
        $this->tab = 'invitations';
        $this->resetPage();

        Flux::toast(variant: 'success', text: __('Invitation sent to :email.', ['email' => $invitation->email]));
    }

    public function edit(int $userId): void
    {
        $user = User::query()->findOrFail($userId);
        Gate::authorize('update', $user);

        $this->resetErrorBag();
        $this->editingUserId = $user->id;
        $this->editName = $user->name;
        $this->editTimezone = $user->timezone;
        $this->editCompanyId = $user->company_id === null ? null : (string) $user->company_id;

        $this->modal('edit-person')->show();
    }

    public function saveEdit(UpdateUser $updateUser): void
    {
        $updateUser->handle(Auth::user(), User::query()->findOrFail($this->editingUserId), [
            'name' => $this->editName,
            'timezone' => $this->editTimezone,
            'company_id' => $this->editCompanyId,
        ]);

        $this->reset('editingUserId', 'editName', 'editTimezone', 'editCompanyId');
        $this->modal('edit-person')->close();

        Flux::toast(variant: 'success', text: __('Changes saved.'));
    }

    public function confirmStatusChange(int $userId): void
    {
        $user = User::query()->findOrFail($userId);
        Gate::authorize('deactivate', $user);

        $this->statusChangeUserId = $user->id;

        $this->modal('confirm-status-change')->show();
    }

    public function changeStatus(DeactivateUser $deactivateUser, ReactivateUser $reactivateUser): void
    {
        $user = User::query()->findOrFail($this->statusChangeUserId);

        if ($user->isActive()) {
            $deactivateUser->handle(Auth::user(), $user);
            $message = __(':name was deactivated.', ['name' => $user->name]);
        } else {
            $reactivateUser->handle(Auth::user(), $user);
            $message = __(':name was reactivated.', ['name' => $user->name]);
        }

        $this->statusChangeUserId = null;
        $this->modal('confirm-status-change')->close();

        Flux::toast(variant: 'success', text: $message);
    }

    public function resendInvitation(int $invitationId, ResendInvitation $resendInvitation): void
    {
        $invitation = $resendInvitation->handle(Auth::user(), Invitation::query()->whereNull('accepted_at')->findOrFail($invitationId));

        Flux::toast(variant: 'success', text: __('Invitation resent to :email.', ['email' => $invitation->email]));
    }

    public function confirmRevocation(int $invitationId): void
    {
        $invitation = Invitation::query()->whereNull('accepted_at')->findOrFail($invitationId);
        Gate::authorize('delete', $invitation);

        $this->revokingInvitationId = $invitation->id;

        $this->modal('confirm-revocation')->show();
    }

    public function revokeInvitation(RevokeInvitation $revokeInvitation): void
    {
        $revokeInvitation->handle(Auth::user(), Invitation::query()->whereNull('accepted_at')->findOrFail($this->revokingInvitationId));

        $this->revokingInvitationId = null;
        $this->modal('confirm-revocation')->close();

        Flux::toast(text: __('Invitation revoked.'));
    }
};
?>

<div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('People') }}</flux:heading>
            <flux:text class="mt-1">{{ __('Admins, clients and subcontractors, and the invitations still waiting for an answer.') }}</flux:text>
        </div>

        <flux:button variant="primary" icon="user-plus" wire:click="openInvitation" data-test="invite-person-button">
            {{ __('Invite person') }}
        </flux:button>
    </div>

    {{-- The four tabs don't fit a phone, so small screens pick the tab from a select bound to the same state. --}}
    <div class="sm:hidden" data-test="people-tab-select">
        <flux:select wire:model.live="tab" :aria-label="__('People to show')">
            <flux:select.option value="admin">{{ __('Admins') }} ({{ $this->tabCounts['admin'] }})</flux:select.option>
            <flux:select.option value="client">{{ __('Clients') }} ({{ $this->tabCounts['client'] }})</flux:select.option>
            <flux:select.option value="subcontractor">{{ __('Subcontractors') }} ({{ $this->tabCounts['subcontractor'] }})</flux:select.option>
            <flux:select.option value="invitations">{{ __('Pending invitations') }} ({{ $this->tabCounts['invitations'] }})</flux:select.option>
        </flux:select>
    </div>

    <div class="max-sm:hidden" data-test="people-tabs">
        <flux:tabs wire:model.live="tab" scrollable scrollable:scrollbar="hide" scrollable:fade>
            <flux:tab name="admin">{{ __('Admins') }} <flux:badge size="sm" class="ms-1">{{ $this->tabCounts['admin'] }}</flux:badge></flux:tab>
            <flux:tab name="client">{{ __('Clients') }} <flux:badge size="sm" class="ms-1">{{ $this->tabCounts['client'] }}</flux:badge></flux:tab>
            <flux:tab name="subcontractor">{{ __('Subcontractors') }} <flux:badge size="sm" class="ms-1">{{ $this->tabCounts['subcontractor'] }}</flux:badge></flux:tab>
            <flux:tab name="invitations">{{ __('Pending invitations') }} <flux:badge size="sm" class="ms-1">{{ $this->tabCounts['invitations'] }}</flux:badge></flux:tab>
        </flux:tabs>
    </div>

    <flux:input
        wire:model.live.debounce.300ms="search"
        icon="magnifying-glass"
        :placeholder="$tab === 'invitations' ? __('Search by email…') : ($tab === 'admin' ? __('Search by name or email…') : __('Search by name, email or company…'))"
        clearable
        class="max-w-sm"
    />

    @if ($tab === 'invitations')
        <flux:table :paginate="$this->invitations" data-test="invitations-table">
            <flux:table.columns>
                <flux:table.column>{{ __('Email') }}</flux:table.column>
                <flux:table.column>{{ __('Type') }}</flux:table.column>
                <flux:table.column>{{ __('Company') }}</flux:table.column>
                <flux:table.column>{{ __('Invited by') }}</flux:table.column>
                <flux:table.column>{{ __('Expires') }}</flux:table.column>
                <flux:table.column></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->invitations as $invitation)
                    <flux:table.row :key="'invitation-'.$invitation->id">
                        <flux:table.cell variant="strong">{{ $invitation->email }}</flux:table.cell>
                        <flux:table.cell><x-admin.user-type-badge :type="$invitation->type" /></flux:table.cell>
                        <flux:table.cell>{{ $invitation->company?->name ?? '—' }}</flux:table.cell>
                        <flux:table.cell>{{ $invitation->invitedBy->name }}</flux:table.cell>
                        <flux:table.cell class="whitespace-nowrap">
                            @if ($invitation->isExpired())
                                <flux:badge size="sm" color="red">{{ __('Expired') }}</flux:badge>
                            @else
                                <time datetime="{{ $invitation->expires_at->toIso8601String() }}" data-test="invitation-expires">{{ $invitation->expires_at->setTimezone(auth()->user()->timezone)->format('M j, Y') }}</time>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            <flux:dropdown position="bottom" align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis-horizontal" inset="top bottom" :aria-label="__('Actions for :email', ['email' => $invitation->email])" />

                                <flux:menu>
                                    <flux:menu.item icon="paper-airplane" wire:click="resendInvitation({{ $invitation->id }})">{{ __('Resend') }}</flux:menu.item>
                                    <flux:menu.item icon="x-mark" variant="danger" wire:click="confirmRevocation({{ $invitation->id }})">{{ __('Revoke') }}</flux:menu.item>
                                </flux:menu>
                            </flux:dropdown>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="6" class="text-center">{{ __('No pending invitations.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    @else
        <flux:table :paginate="$this->people" data-test="people-table">
            <flux:table.columns>
                <flux:table.column>{{ __('Name') }}</flux:table.column>
                <flux:table.column>{{ __('Email') }}</flux:table.column>
                <flux:table.column>{{ __('Type') }}</flux:table.column>
                <flux:table.column>{{ __('Company') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                <flux:table.column></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->people as $person)
                    <flux:table.row :key="'person-'.$person->id">
                        <flux:table.cell>
                            <x-user-chip :user="$person" :viewer="auth()->user()" />
                        </flux:table.cell>
                        <flux:table.cell>{{ $person->email }}</flux:table.cell>
                        <flux:table.cell><x-admin.user-type-badge :type="$person->type" /></flux:table.cell>
                        <flux:table.cell>{{ $person->company?->name ?? '—' }}</flux:table.cell>
                        <flux:table.cell>
                            @if ($person->isActive())
                                <flux:badge size="sm" color="green">{{ __('Active') }}</flux:badge>
                            @else
                                <flux:badge size="sm" color="zinc">{{ __('Deactivated') }}</flux:badge>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            <flux:dropdown position="bottom" align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis-horizontal" inset="top bottom" :aria-label="__('Actions for :name', ['name' => $person->name])" />

                                <flux:menu>
                                    <flux:menu.item icon="pencil-square" wire:click="edit({{ $person->id }})">{{ __('Edit') }}</flux:menu.item>

                                    @unless ($person->is(auth()->user()))
                                        @if ($person->isActive())
                                            <flux:menu.item icon="no-symbol" variant="danger" wire:click="confirmStatusChange({{ $person->id }})">{{ __('Deactivate') }}</flux:menu.item>
                                        @else
                                            <flux:menu.item icon="arrow-path" wire:click="confirmStatusChange({{ $person->id }})">{{ __('Reactivate') }}</flux:menu.item>
                                        @endif
                                    @endunless
                                </flux:menu>
                            </flux:dropdown>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="6" class="text-center">
                            {{ $search === '' ? __('Nobody here yet.') : __('Nobody matches your search.') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    @endif

    <flux:modal name="invite-person" class="md:w-[32rem]">
        <form wire:submit="invite" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Invite person') }}</flux:heading>
                <flux:text class="mt-2">{{ __('They’ll get an email with a link to set their name and password. The link expires in 7 days.') }}</flux:text>
            </div>

            <flux:field>
                <flux:label>{{ __('Email') }}</flux:label>
                <flux:input wire:model="inviteEmail" type="email" required autocomplete="off" :invalid="$errors->has('email')" />
                <flux:error name="email" />
            </flux:field>

            <flux:field>
                <flux:label>{{ __('Type') }}</flux:label>
                <flux:radio.group wire:model.live="inviteType" variant="segmented">
                    @foreach (App\Enums\UserType::cases() as $userType)
                        <flux:radio :value="$userType->value" :label="$userType->label()" />
                    @endforeach
                </flux:radio.group>
                <flux:error name="type" />
            </flux:field>

            @if ($inviteType !== App\Enums\UserType::Admin->value)
                @php
                    $invitesClient = $inviteType === App\Enums\UserType::Client->value;
                @endphp

                <flux:field>
                    <flux:label :badge="$invitesClient ? null : __('Optional')">{{ __('Company') }}</flux:label>

                    @unless ($invitesClient)
                        <flux:description>{{ __('The firm this subcontractor works through, if any. Only admins see it.') }}</flux:description>
                    @endunless

                    <flux:select
                        wire:model.live="inviteCompanyId"
                        variant="listbox"
                        searchable
                        :clearable="! $invitesClient"
                        :placeholder="$invitesClient ? __('Choose a company…') : __('No company')"
                        :invalid="$errors->has('company')"
                        data-test="invite-company"
                    >
                        @foreach ($this->companies as $company)
                            <flux:select.option :value="(string) $company->id" wire:key="invite-company-{{ $company->id }}">{{ $company->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="company" />
                </flux:field>
            @endif

            @if ($inviteType !== App\Enums\UserType::Admin->value)
                <flux:field>
                    <flux:label>{{ __('Projects') }}</flux:label>
                    <flux:description>
                        {{ $inviteType === App\Enums\UserType::Client->value
                            ? __('A client can join their own company’s projects.')
                            : __('The projects this subcontractor will work on.') }}
                    </flux:description>
                    <flux:pillbox
                        wire:model="inviteProjectIds"
                        multiple
                        searchable
                        :placeholder="__('Choose projects…')"
                        :disabled="$this->inviteProjects->isEmpty()"
                        :invalid="$errors->has('projects')"
                    >
                        @foreach ($this->inviteProjects as $project)
                            <flux:pillbox.option :value="(string) $project->id" wire:key="invite-project-{{ $project->id }}">
                                {{ $inviteType === App\Enums\UserType::Client->value ? $project->name : $project->name.' · '.$project->company->name }}
                            </flux:pillbox.option>
                        @endforeach
                    </flux:pillbox>
                    <flux:error name="projects" />
                </flux:field>
            @else
                <flux:text>{{ __('Admins see every project, so they don’t join any.') }}</flux:text>
            @endif

            <div class="flex gap-2">
                <flux:spacer />

                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button type="submit" variant="primary" data-test="send-invitation-button">{{ __('Send invitation') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="edit-person" class="md:w-[32rem]">
        <form wire:submit="saveEdit" class="space-y-6">
            <flux:heading size="lg">{{ __('Edit person') }}</flux:heading>

            {{-- The timezone list is long, so the fields only render while someone is being edited. --}}
            @if ($this->editingUser)
                <div class="flex flex-wrap items-center gap-2">
                    <flux:text>{{ $this->editingUser->email }}</flux:text>
                    <x-admin.user-type-badge :type="$this->editingUser->type" />
                </div>

                <flux:field>
                    <flux:label>{{ __('Name') }}</flux:label>
                    <flux:input wire:model="editName" required :invalid="$errors->has('name')" />
                    <flux:error name="name" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Timezone') }}</flux:label>
                    <flux:select wire:model="editTimezone" :invalid="$errors->has('timezone')">
                        @foreach ($this->timezones as $timezone)
                            <option value="{{ $timezone }}">{{ $timezone }}</option>
                        @endforeach
                    </flux:select>
                    <flux:error name="timezone" />
                </flux:field>

                @if (! $this->editingUser->isAdmin())
                    @php
                        $editsClient = $this->editingUser->isClient();
                    @endphp

                    <flux:field>
                        <flux:label :badge="$editsClient ? null : __('Optional')">{{ __('Company') }}</flux:label>
                        <flux:description>
                            {{ $editsClient
                                ? __('Moving a client to another company removes them from the old company’s projects.')
                                : __('The firm this subcontractor works through, if any. Only admins see it; it doesn’t change their projects.') }}
                        </flux:description>
                        <flux:select
                            wire:model="editCompanyId"
                            variant="listbox"
                            searchable
                            :clearable="! $editsClient"
                            :placeholder="$editsClient ? __('Choose a company…') : __('No company')"
                            :invalid="$errors->has('company_id')"
                            data-test="edit-company"
                        >
                            @foreach ($this->companies as $company)
                                <flux:select.option :value="(string) $company->id" wire:key="edit-company-{{ $company->id }}">
                                    {{ $company->name }}{{ $company->isArchived() ? ' ('.__('archived').')' : '' }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error name="company_id" />
                    </flux:field>
                @endif
            @endif

            <div class="flex gap-2">
                <flux:spacer />

                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button type="submit" variant="primary" data-test="save-person-button">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="confirm-status-change" class="md:w-96">
        <div class="space-y-6">
            @if ($this->statusChangeUser?->isActive())
                <div>
                    <flux:heading size="lg">{{ __('Deactivate :name?', ['name' => $this->statusChangeUser->name]) }}</flux:heading>
                    <flux:text class="mt-2">{{ __('They’ll be signed out everywhere and can’t sign in or reply by email. Their running timer is discarded. You can reactivate them later.') }}</flux:text>
                </div>
            @elseif ($this->statusChangeUser)
                <div>
                    <flux:heading size="lg">{{ __('Reactivate :name?', ['name' => $this->statusChangeUser->name]) }}</flux:heading>
                    <flux:text class="mt-2">{{ __('They’ll be able to sign in again, with the same project access as before.') }}</flux:text>
                </div>
            @endif

            <div class="flex gap-2">
                <flux:spacer />

                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button
                    :variant="$this->statusChangeUser?->isActive() ? 'danger' : 'primary'"
                    wire:click="changeStatus"
                    data-test="confirm-status-change-button"
                >
                    {{ $this->statusChangeUser?->isActive() ? __('Deactivate') : __('Reactivate') }}
                </flux:button>
            </div>
        </div>
    </flux:modal>

    <flux:modal name="confirm-revocation" class="md:w-96">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Revoke invitation?') }}</flux:heading>

                @if ($this->revokingInvitation)
                    <flux:text class="mt-2">{{ __('The invitation link sent to :email will stop working.', ['email' => $this->revokingInvitation->email]) }}</flux:text>
                @endif
            </div>

            <div class="flex gap-2">
                <flux:spacer />

                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="danger" wire:click="revokeInvitation" data-test="confirm-revocation-button">{{ __('Revoke') }}</flux:button>
            </div>
        </div>
    </flux:modal>
</div>
