{{--
    A project card for the projects index. The page loads everything it shows: the company, `people` (the owner and
    members the viewer may see), the viewer-scoped `visible_tasks_count` and `completed_tasks_count`, and the
    viewer's own `viewer_starred_at`.

    Usage: <x-projects.card :project="$project" :viewer="$viewer" />
--}}
@props([
    'project',
    'viewer',
])

@php
    $isStarred = $project->viewer_starred_at !== null;
    $total = (int) $project->visible_tasks_count;
    $completed = (int) $project->completed_tasks_count;
    $percent = $total === 0 ? 0 : (int) round($completed / $total * 100);
@endphp

<flux:card {{ $attributes->class('flex flex-col gap-4') }} data-project-card="{{ $project->id }}">
    <div class="flex items-start justify-between gap-3">
        <div class="min-w-0 space-y-1">
            <flux:heading size="lg" level="2" class="truncate">
                <flux:link :href="route('projects.show', $project)" wire:navigate variant="ghost">{{ $project->name }}</flux:link>
            </flux:heading>

            <flux:text size="sm" class="flex items-center gap-1.5">
                <flux:icon.building-office-2 variant="micro" class="shrink-0" />
                <span class="truncate">{{ $project->company->name }}</span>
            </flux:text>
        </div>

        <div class="flex shrink-0 items-center gap-1">
            @if ($project->isArchived())
                <flux:badge size="sm" color="zinc">{{ __('Archived') }}</flux:badge>
            @endif

            <flux:button
                variant="ghost"
                size="sm"
                square
                icon="star"
                :icon:variant="$isStarred ? 'solid' : 'outline'"
                :class="$isStarred ? 'text-amber-500! dark:text-amber-400!' : ''"
                wire:click="toggleStar({{ $project->id }})"
                :aria-label="$isStarred ? __('Unstar project') : __('Star project')"
                :aria-pressed="$isStarred ? 'true' : 'false'"
                data-test="star-project-{{ $project->id }}"
            />
        </div>
    </div>

    @if (filled($project->description))
        <flux:text class="line-clamp-2">{{ \Illuminate\Support\Str::limit($project->description, 160) }}</flux:text>
    @endif

    <div class="mt-auto space-y-2">
        <div class="flex items-center justify-between gap-2">
            <flux:text size="sm" data-test="task-progress">{{ __('Completed tasks: :completed / :total', ['completed' => $completed, 'total' => $total]) }}</flux:text>
            <flux:text size="sm" class="tabular-nums">{{ $percent }}%</flux:text>
        </div>

        <flux:progress :value="$percent" color="green" class="h-1.5" />
    </div>

    <div class="flex min-h-6 items-center justify-between gap-2">
        <x-projects.people :people="$project->people" :viewer="$viewer" :limit="6" />

        @if ($viewer->isAdmin())
            <flux:button
                variant="ghost"
                size="sm"
                icon="cog-6-tooth"
                :href="route('projects.settings', $project)"
                wire:navigate
                class="ms-auto"
            >{{ __('Settings') }}</flux:button>
        @endif
    </div>
</flux:card>
