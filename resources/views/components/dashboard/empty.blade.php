{{--
    A quiet empty state inside a dashboard card or page section.

    Usage: <x-dashboard.empty icon="check-circle">{{ __('Nothing due.') }}</x-dashboard.empty>
--}}
@props([
    'icon' => 'inbox',
])

<div {{ $attributes->class('flex flex-col items-center gap-2 px-4 py-8 text-center') }} data-test="empty-state">
    <flux:icon :name="$icon" class="size-7 text-zinc-300 dark:text-zinc-600" />

    <flux:text>{{ $slot }}</flux:text>
</div>
