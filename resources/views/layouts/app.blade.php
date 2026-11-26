<x-layouts::app.sidebar :title="$title ?? null">
    <flux:main class="p-0! lg:p-0!">
        <div
            class="sticky top-0 z-20 flex min-h-14 w-full items-center gap-2 border-b border-zinc-200 bg-white/90 px-6 backdrop-blur lg:px-8 dark:border-zinc-700 dark:bg-zinc-800/90"
            data-test="top-bar"
        >
            <div class="min-w-0">
                {{ $breadcrumbs ?? '' }}
            </div>

            <flux:spacer />

            @persist('timer')
                <livewire:time.indicator />
            @endpersist

            <livewire:notifications.bell />
        </div>

        <div class="p-6 lg:p-8">
            {{ $slot }}
        </div>
    </flux:main>
</x-layouts::app.sidebar>
