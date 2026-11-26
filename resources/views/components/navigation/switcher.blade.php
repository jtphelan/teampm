{{--
    A breadcrumb segment's sibling switcher: a chevrons-up-down button opening a navmenu of the siblings, or a
    searchable flux:command in a popover once there are more than a dozen. Items with a taskId are task links
    (data-task-link), so the task panel opens them in place; everything else navigates with wire:navigate.

    Usage: <x-navigation.switcher :label="__('Switch project')" :items="$items" :search-placeholder="__('Search…')" />
    Each item: ['key' => string, 'label' => string, 'href' => string, 'current' => bool, 'taskId' => int|null].
--}}
@props([
    'label',
    'items' => [],
    'searchPlaceholder' => null,
])

@php
    $isSearchable = count($items) > 12;
@endphp

<flux:dropdown position="bottom" align="start">
    <flux:button variant="ghost" size="xs" square icon="chevrons-up-down" :aria-label="$label" />

    @if ($isSearchable)
        <flux:popover class="w-72 p-0!" data-switcher="command">
            <flux:command class="border-none shadow-none">
                <flux:command.input :placeholder="$searchPlaceholder ?? __('Search…')" clearable />

                <flux:command.items class="max-h-80">
                    @foreach ($items as $item)
                        <flux:command.item
                            wire:key="switcher-{{ $item['key'] }}"
                            x-on:click="$followLink({{ Js::from($item['href']) }}, {{ Js::from($item['taskId']) }})"
                            :data-task-link="$item['taskId']"
                            :data-href="$item['href']"
                        >
                            <span class="truncate">{{ $item['label'] }}</span>

                            @if ($item['current'])
                                <flux:icon.check variant="mini" class="ms-auto shrink-0 text-zinc-400" />
                            @endif
                        </flux:command.item>
                    @endforeach
                </flux:command.items>
            </flux:command>
        </flux:popover>
    @else
        <flux:navmenu class="max-h-80 max-w-80 overflow-y-auto" data-switcher="navmenu">
            @foreach ($items as $item)
                @if ($item['taskId'] !== null)
                    <flux:navmenu.item
                        :href="$item['href']"
                        data-task-link="{{ $item['taskId'] }}"
                        wire:key="switcher-{{ $item['key'] }}"
                        :icon:trailing="$item['current'] ? 'check' : null"
                    ><span class="truncate">{{ $item['label'] }}</span></flux:navmenu.item>
                @else
                    <flux:navmenu.item
                        :href="$item['href']"
                        wire:navigate
                        wire:key="switcher-{{ $item['key'] }}"
                        :icon:trailing="$item['current'] ? 'check' : null"
                    ><span class="truncate">{{ $item['label'] }}</span></flux:navmenu.item>
                @endif
            @endforeach
        </flux:navmenu>
    @endif
</flux:dropdown>
