{{--
    One side's task description inside tasks.detail: the sanitized HTML, an Edit button when the viewer may edit it,
    and the rich editor while they do (bound to the detail component's descriptionDraft). Only render it for a side
    the viewer may see.

    Usage: <x-tasks.description :side="$side" :html="$task->descriptionFor($side)" :editing="false" :editable="true" />
--}}
@props([
    'side',
    'html' => null,
    'editing' => false,
    'editable' => false,
])

<div class="space-y-3" data-description-side="{{ $side->value }}">
    @if ($editing)
        <x-rich-editor wire:model="descriptionDraft" :aria-label="__('Description')" />

        <flux:error name="descriptionDraft" />

        <div class="flex gap-2">
            <flux:button size="sm" variant="primary" wire:click="saveDescription">{{ __('Save') }}</flux:button>
            <flux:button size="sm" variant="ghost" wire:click="cancelDescription">{{ __('Cancel') }}</flux:button>
        </div>
    @else
        @if (filled($html))
            <x-rich-text :html="$html" />
        @else
            <flux:text>{{ __('No description yet.') }}</flux:text>
        @endif

        @if ($editable)
            <flux:button size="sm" variant="ghost" icon="pencil-square" wire:click="editDescription('{{ $side->value }}')" class="-ms-2">
                {{ __('Edit description') }}
            </flux:button>
        @endif
    @endif
</div>
