<?php

use App\Actions\Admin\Companies\ArchiveCompany;
use App\Actions\Admin\Companies\CreateCompany;
use App\Actions\Admin\Companies\UnarchiveCompany;
use App\Actions\Admin\Companies\UpdateCompany;
use App\Enums\UserType;
use App\Models\Company;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Companies')] class extends Component
{
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    #[Locked]
    public ?int $editingCompanyId = null;

    public string $name = '';

    #[Locked]
    public ?int $archivingCompanyId = null;

    public function mount(): void
    {
        Gate::authorize('viewAny', Company::class);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /**
     * @return LengthAwarePaginator<int, Company>
     */
    #[Computed]
    public function companies(): LengthAwarePaginator
    {
        return Company::query()
            ->withCount([
                'users as clients_count' => fn ($query) => $query->where('type', UserType::Client),
                'users as subcontractors_count' => fn ($query) => $query->where('type', UserType::Subcontractor),
                'projects',
            ])
            ->when($this->search !== '', fn ($query) => $query->whereContains('name', $this->search))
            ->orderByRaw('archived_at is not null')
            ->orderBy('name')
            ->paginate(25);
    }

    public function create(): void
    {
        $this->resetErrorBag();
        $this->reset('editingCompanyId', 'name');

        $this->modal('company-form')->show();
    }

    public function edit(int $companyId): void
    {
        $company = Company::query()->findOrFail($companyId);
        Gate::authorize('update', $company);

        $this->resetErrorBag();
        $this->editingCompanyId = $company->id;
        $this->name = $company->name;

        $this->modal('company-form')->show();
    }

    public function save(CreateCompany $createCompany, UpdateCompany $updateCompany): void
    {
        if ($this->editingCompanyId === null) {
            $createCompany->handle(Auth::user(), ['name' => $this->name]);
            Flux::toast(variant: 'success', text: __('Company created.'));
        } else {
            $updateCompany->handle(Auth::user(), Company::query()->findOrFail($this->editingCompanyId), ['name' => $this->name]);
            Flux::toast(variant: 'success', text: __('Company updated.'));
        }

        $this->reset('editingCompanyId', 'name');
        $this->modal('company-form')->close();
    }

    #[Computed]
    public function archivingCompany(): ?Company
    {
        return $this->archivingCompanyId === null ? null : Company::query()->find($this->archivingCompanyId);
    }

    public function confirmArchive(int $companyId): void
    {
        $company = Company::query()->findOrFail($companyId);
        Gate::authorize('update', $company);

        $this->archivingCompanyId = $company->id;

        $this->modal('confirm-archive')->show();
    }

    public function archive(ArchiveCompany $archiveCompany): void
    {
        $archiveCompany->handle(Auth::user(), Company::query()->findOrFail($this->archivingCompanyId));

        $this->archivingCompanyId = null;
        $this->modal('confirm-archive')->close();

        Flux::toast(text: __('Company archived.'));
    }

    public function unarchive(int $companyId, UnarchiveCompany $unarchiveCompany): void
    {
        $unarchiveCompany->handle(Auth::user(), Company::query()->findOrFail($companyId));

        Flux::toast(text: __('Company restored.'));
    }
};
?>

<div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Companies') }}</flux:heading>
            <flux:text class="mt-1">{{ __('Client companies. Every client and every project belongs to one.') }}</flux:text>
        </div>

        <flux:button variant="primary" icon="plus" wire:click="create" data-test="create-company-button">
            {{ __('New company') }}
        </flux:button>
    </div>

    <flux:input
        wire:model.live.debounce.300ms="search"
        icon="magnifying-glass"
        :placeholder="__('Search companies…')"
        clearable
        class="max-w-sm"
    />

    <flux:table :paginate="$this->companies">
        <flux:table.columns>
            <flux:table.column>{{ __('Name') }}</flux:table.column>
            <flux:table.column align="end">{{ __('Clients') }}</flux:table.column>
            <flux:table.column align="end">{{ __('Subcontractors') }}</flux:table.column>
            <flux:table.column align="end">{{ __('Projects') }}</flux:table.column>
            <flux:table.column>{{ __('Status') }}</flux:table.column>
            <flux:table.column></flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->companies as $company)
                <flux:table.row :key="$company->id">
                    <flux:table.cell variant="strong">{{ $company->name }}</flux:table.cell>
                    <flux:table.cell align="end">{{ $company->clients_count }}</flux:table.cell>
                    <flux:table.cell align="end" data-test="company-subcontractors-{{ $company->id }}">{{ $company->subcontractors_count }}</flux:table.cell>
                    <flux:table.cell align="end">{{ $company->projects_count }}</flux:table.cell>
                    <flux:table.cell>
                        @if ($company->isArchived())
                            <flux:badge size="sm" color="zinc">{{ __('Archived') }}</flux:badge>
                        @else
                            <flux:badge size="sm" color="green">{{ __('Active') }}</flux:badge>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell align="end">
                        <flux:dropdown position="bottom" align="end">
                            <flux:button variant="ghost" size="sm" icon="ellipsis-horizontal" inset="top bottom" :aria-label="__('Actions for :name', ['name' => $company->name])" />

                            <flux:menu>
                                <flux:menu.item icon="pencil-square" wire:click="edit({{ $company->id }})">{{ __('Edit') }}</flux:menu.item>

                                @if ($company->isArchived())
                                    <flux:menu.item icon="arrow-uturn-left" wire:click="unarchive({{ $company->id }})">{{ __('Restore') }}</flux:menu.item>
                                @else
                                    <flux:menu.item icon="archive-box" wire:click="confirmArchive({{ $company->id }})">{{ __('Archive') }}</flux:menu.item>
                                @endif
                            </flux:menu>
                        </flux:dropdown>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="6" class="text-center">
                        {{ $search === '' ? __('No companies yet.') : __('No companies match your search.') }}
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    <flux:modal name="company-form" class="md:w-96">
        <form wire:submit="save" class="space-y-6">
            <flux:heading size="lg">{{ $editingCompanyId === null ? __('New company') : __('Edit company') }}</flux:heading>

            <flux:input wire:model="name" :label="__('Name')" required autofocus />

            <div class="flex gap-2">
                <flux:spacer />

                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button type="submit" variant="primary" data-test="save-company-button">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="confirm-archive" class="md:w-96">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">
                    {{ $this->archivingCompany ? __('Archive :name?', ['name' => $this->archivingCompany->name]) : __('Archive company?') }}
                </flux:heading>
                <flux:text class="mt-2">{{ __('It won’t be offered for new clients any more. Its people and projects stay as they are, and you can restore it later.') }}</flux:text>
            </div>

            <div class="flex gap-2">
                <flux:spacer />

                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="danger" wire:click="archive" data-test="confirm-archive-button">{{ __('Archive') }}</flux:button>
            </div>
        </div>
    </flux:modal>
</div>
