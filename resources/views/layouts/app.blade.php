{{--
    The app shell. The top bar is the only header row at every width: below lg it also carries the sidebar toggle,
    and the profile menu lives in the sidebar drawer, so a running timer never pushes the bar onto a second row. Below
    lg the bar sits under the sidebar drawer and its backdrop (z-20).
--}}
@php
    $searchShortcut = Str::contains((string) request()->userAgent(), ['Macintosh', 'Mac OS X', 'iPhone', 'iPad']) ? '⌘K' : 'Ctrl K';
@endphp

<x-layouts::app.sidebar :title="$title ?? null">
    <flux:main class="p-0! lg:p-0!">
        <div
            class="sticky top-0 z-10 flex min-h-14 w-full items-center gap-1 border-b border-zinc-200 bg-white/90 px-4 backdrop-blur sm:gap-2 sm:px-6 lg:z-20 lg:px-8 dark:border-zinc-700 dark:bg-zinc-800/90"
            data-test="top-bar"
        >
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" data-test="sidebar-toggle" />

            <div class="min-w-0">
                {{ $breadcrumbs ?? '' }}
            </div>

            <flux:spacer />

            <flux:modal.trigger name="search-palette">
                <flux:button variant="ghost" size="sm" square icon="magnifying-glass" class="md:hidden" :aria-label="__('Search')" data-test="search-button" />

                <div class="w-56 shrink-0 max-md:hidden">
                    <flux:input
                        as="button"
                        size="sm"
                        icon="magnifying-glass"
                        :placeholder="__('Search…')"
                        :kbd="$searchShortcut"
                        :aria-label="__('Search')"
                        data-test="search-field"
                    />
                </div>
            </flux:modal.trigger>

            @persist('timer')
                <livewire:time.indicator />
            @endpersist

            <livewire:notifications.bell />
        </div>

        <div class="p-6 lg:p-8">
            {{ $slot }}
        </div>

        <livewire:search.palette />
    </flux:main>
</x-layouts::app.sidebar>
