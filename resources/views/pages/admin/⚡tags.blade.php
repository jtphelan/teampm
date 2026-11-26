<?php

use App\Actions\Admin\Tags\CreateTag;
use App\Actions\Admin\Tags\DeleteTag;
use App\Actions\Admin\Tags\TagPalette;
use App\Actions\Admin\Tags\UpdateTag;
use App\Models\Tag;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Everyone may list tags (TagPolicy::viewAny), but only admins manage them, so the page authorizes `create`.
 */
new #[Title('Tags')] class extends Component
{
    #[Locked]
    public ?int $editingTagId = null;

    #[Locked]
    public ?int $deletingTagId = null;

    public string $name = '';

    public string $color = 'zinc';

    public function mount(): void
    {
        Gate::authorize('create', Tag::class);
    }

    /**
     * @return Collection<int, Tag>
     */
    #[Computed]
    public function tags(): Collection
    {
        return Tag::query()->withCount('tasks')->orderBy('name')->get();
    }

    #[Computed]
    public function deletingTag(): ?Tag
    {
        return $this->deletingTagId === null
            ? null
            : Tag::query()->withCount('tasks')->find($this->deletingTagId);
    }

    /**
     * @return list<string>
     */
    #[Computed]
    public function colors(): array
    {
        return TagPalette::COLORS;
    }

    public function create(): void
    {
        $this->resetErrorBag();
        $this->reset('editingTagId', 'name', 'color');

        $this->modal('tag-form')->show();
    }

    public function edit(int $tagId): void
    {
        $tag = Tag::query()->findOrFail($tagId);
        Gate::authorize('update', $tag);

        $this->resetErrorBag();
        $this->editingTagId = $tag->id;
        $this->name = $tag->name;
        $this->color = $tag->color;

        $this->modal('tag-form')->show();
    }

    public function save(CreateTag $createTag, UpdateTag $updateTag): void
    {
        $input = ['name' => $this->name, 'color' => $this->color];

        if ($this->editingTagId === null) {
            $createTag->handle(Auth::user(), $input);
            Flux::toast(variant: 'success', text: __('Tag created.'));
        } else {
            $updateTag->handle(Auth::user(), Tag::query()->findOrFail($this->editingTagId), $input);
            Flux::toast(variant: 'success', text: __('Tag updated.'));
        }

        $this->reset('editingTagId', 'name', 'color');
        $this->modal('tag-form')->close();
    }

    public function confirmDeletion(int $tagId): void
    {
        $tag = Tag::query()->findOrFail($tagId);
        Gate::authorize('delete', $tag);

        $this->deletingTagId = $tag->id;

        $this->modal('confirm-tag-deletion')->show();
    }

    public function delete(DeleteTag $deleteTag): void
    {
        $deleteTag->handle(Auth::user(), Tag::query()->findOrFail($this->deletingTagId));

        $this->deletingTagId = null;
        $this->modal('confirm-tag-deletion')->close();

        Flux::toast(text: __('Tag deleted.'));
    }
};
?>

<div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Tags') }}</flux:heading>
            <flux:text class="mt-1">{{ __('One global list of tags. Only admins apply them to tasks.') }}</flux:text>
        </div>

        <flux:button variant="primary" icon="plus" wire:click="create" data-test="create-tag-button">
            {{ __('New tag') }}
        </flux:button>
    </div>

    <flux:table>
        <flux:table.columns>
            <flux:table.column>{{ __('Tag') }}</flux:table.column>
            <flux:table.column>{{ __('Color') }}</flux:table.column>
            <flux:table.column align="end">{{ __('Tasks') }}</flux:table.column>
            <flux:table.column></flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->tags as $tag)
                <flux:table.row :key="$tag->id">
                    <flux:table.cell>
                        <flux:badge size="sm" :color="$tag->color">{{ $tag->name }}</flux:badge>
                    </flux:table.cell>
                    <flux:table.cell>{{ ucfirst($tag->color) }}</flux:table.cell>
                    <flux:table.cell align="end">{{ $tag->tasks_count }}</flux:table.cell>
                    <flux:table.cell align="end">
                        <flux:dropdown position="bottom" align="end">
                            <flux:button variant="ghost" size="sm" icon="ellipsis-horizontal" inset="top bottom" :aria-label="__('Actions for :name', ['name' => $tag->name])" />

                            <flux:menu>
                                <flux:menu.item icon="pencil-square" wire:click="edit({{ $tag->id }})">{{ __('Edit') }}</flux:menu.item>
                                <flux:menu.item icon="trash" variant="danger" wire:click="confirmDeletion({{ $tag->id }})">{{ __('Delete') }}</flux:menu.item>
                            </flux:menu>
                        </flux:dropdown>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="4" class="text-center">{{ __('No tags yet.') }}</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    <flux:modal name="tag-form" class="md:w-96">
        <form wire:submit="save" class="space-y-6">
            <flux:heading size="lg">{{ $editingTagId === null ? __('New tag') : __('Edit tag') }}</flux:heading>

            <flux:input wire:model.live.debounce.300ms="name" :label="__('Name')" required autofocus maxlength="50" />

            <flux:select wire:model.live="color" variant="listbox" :label="__('Color')">
                @foreach ($this->colors as $paletteColor)
                    <flux:select.option :value="$paletteColor" wire:key="color-{{ $paletteColor }}">
                        <flux:badge size="sm" :color="$paletteColor">{{ ucfirst($paletteColor) }}</flux:badge>
                    </flux:select.option>
                @endforeach
            </flux:select>

            <flux:field>
                <flux:label>{{ __('Preview') }}</flux:label>
                <div>
                    <flux:badge :color="$color">{{ $name === '' ? __('Tag name') : $name }}</flux:badge>
                </div>
            </flux:field>

            <div class="flex gap-2">
                <flux:spacer />

                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button type="submit" variant="primary" data-test="save-tag-button">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="confirm-tag-deletion" class="md:w-96">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Delete tag?') }}</flux:heading>

                @if ($this->deletingTag)
                    <flux:text class="mt-2">
                        {{ trans_choice('“:name” will be removed from :count task.|“:name” will be removed from :count tasks.', $this->deletingTag->tasks_count, ['name' => $this->deletingTag->name]) }}
                        {{ __('This can’t be undone.') }}
                    </flux:text>
                @endif
            </div>

            <div class="flex gap-2">
                <flux:spacer />

                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="danger" wire:click="delete" data-test="confirm-delete-tag-button">{{ __('Delete tag') }}</flux:button>
            </div>
        </div>
    </flux:modal>
</div>
