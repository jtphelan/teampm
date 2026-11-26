{{--
    Small "hidden from clients / subcontractors" indicators for a task or task list. Only render this for admins:
    to anyone else a hidden record does not exist.

    Usage: <x-projects.hidden-flags :record="$task" />
--}}
@props([
    'record',
])

@if ($record->hidden_from_clients || $record->hidden_from_subcontractors)
    <span {{ $attributes->class('inline-flex shrink-0 items-center gap-1') }}>
        @if ($record->hidden_from_clients)
            <flux:tooltip :content="__('Hidden from clients')">
                <flux:badge size="sm" color="blue" icon="eye-slash" data-hidden-from="clients">
                    <span class="sr-only">{{ __('Hidden from clients') }}</span>
                    <span aria-hidden="true">{{ __('C') }}</span>
                </flux:badge>
            </flux:tooltip>
        @endif

        @if ($record->hidden_from_subcontractors)
            <flux:tooltip :content="__('Hidden from subcontractors')">
                <flux:badge size="sm" color="amber" icon="eye-slash" data-hidden-from="subcontractors">
                    <span class="sr-only">{{ __('Hidden from subcontractors') }}</span>
                    <span aria-hidden="true">{{ __('S') }}</span>
                </flux:badge>
            </flux:tooltip>
        @endif
    </span>
@endif
