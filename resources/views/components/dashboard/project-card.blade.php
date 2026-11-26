{{--
    A small card for a starred project (App\Actions\Dashboard\StarredProjects): its name, company and the
    viewer-scoped `open_tasks_count`.

    Usage: <x-dashboard.project-card :project="$project" wire:key="…" />
--}}
@props([
    'project',
])

@php
    $openTasks = (int) $project->open_tasks_count;
@endphp

<a
    href="{{ route('projects.show', $project) }}"
    wire:navigate
    {{ $attributes->class('block rounded-xl focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent') }}
    data-project-card="{{ $project->id }}"
>
    <flux:card size="sm" class="h-full hover:bg-zinc-50 dark:hover:bg-zinc-700">
        <flux:heading class="flex min-w-0 items-center gap-1.5">
            <flux:icon.star variant="micro" class="shrink-0 text-amber-500 dark:text-amber-400" />
            <span class="truncate">{{ $project->name }}</span>
        </flux:heading>

        <flux:text size="sm" class="mt-1 truncate">{{ $project->company->name }}</flux:text>

        <flux:text size="sm" class="mt-2 tabular-nums" data-test="open-tasks">{{ trans_choice(':count open task|:count open tasks', $openTasks, ['count' => $openTasks]) }}</flux:text>
    </flux:card>
</a>
