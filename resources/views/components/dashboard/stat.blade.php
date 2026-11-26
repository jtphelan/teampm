{{--
    A dashboard stat tile: a label, an icon and a number, linking to where the number comes from. `$alert` turns a
    non-zero number red.

    Usage: <x-dashboard.stat :label="__('Overdue')" :value="3" icon="exclamation-triangle" :href="route('my-work')" alert />
--}}
@props([
    'label',
    'value',
    'icon',
    'href',
    'alert' => false,
])

<a href="{{ $href }}" wire:navigate {{ $attributes->class('block rounded-xl focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent') }}>
    <flux:card size="sm" class="h-full hover:bg-zinc-50 dark:hover:bg-zinc-700">
        <div class="flex items-center justify-between gap-2">
            <flux:text>{{ $label }}</flux:text>
            <flux:icon :name="$icon" variant="mini" class="text-zinc-400 dark:text-zinc-500" />
        </div>

        <div
            @class([
                'mt-2 text-3xl font-semibold tabular-nums',
                'text-red-600 dark:text-red-400' => $alert && $value > 0,
                'text-zinc-800 dark:text-white' => ! ($alert && $value > 0),
            ])
            data-test="stat-value"
        >{{ $value }}</div>
    </flux:card>
</a>
