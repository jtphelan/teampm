{{--
    The task flyout's loading state: shown while tasks.panel loads a task, with a working close button.

    Usage: <x-tasks.skeleton />
--}}
<div class="space-y-8" data-test="task-panel-skeleton" aria-busy="true">
    <div class="flex items-start justify-between gap-4">
        <flux:skeleton.group animate="shimmer" class="flex flex-1 items-center gap-3">
            <flux:skeleton class="size-8 shrink-0 rounded-full" />

            <div class="flex-1 space-y-2">
                <flux:skeleton.line class="w-40" />
                <flux:skeleton class="h-7 w-2/3 rounded-md" />
            </div>
        </flux:skeleton.group>

        <flux:modal.close>
            <flux:button variant="ghost" size="sm" icon="x-mark" :aria-label="__('Close')" />
        </flux:modal.close>
    </div>

    <div class="flex flex-col gap-8 lg:flex-row">
        <flux:skeleton.group animate="shimmer" class="order-2 min-w-0 flex-1 space-y-3 lg:order-1">
            <flux:skeleton.line class="w-1/4" />
            <flux:skeleton.line />
            <flux:skeleton.line />
            <flux:skeleton.line class="w-3/4" />
        </flux:skeleton.group>

        <flux:skeleton.group animate="shimmer" class="order-1 space-y-4 lg:order-2 lg:w-80">
            @foreach (range(1, 6) as $row)
                <div class="flex items-center gap-4">
                    <flux:skeleton.line class="w-20" />
                    <flux:skeleton class="h-8 flex-1 rounded-md" />
                </div>
            @endforeach
        </flux:skeleton.group>
    </div>
</div>
