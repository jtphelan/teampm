{{--
    One of the viewer's tasks on the dashboard or My Work. The caller loads everything it shows (MyTasks::loadForRows):
    the project, the task list and `assignees`, already limited to people the viewer may see.

    The title links to the task's URL with wire:navigate, which opens the project page with the flyout already open.
    Completion is shown, not toggled. `$window` (App\Actions\Dashboard\DueDateWindow) decides what is overdue on the
    viewer's own calendar. `:show-assignees="false"` leaves out the avatar stack.

    Usage: <x-dashboard.task-row :task="$task" :viewer="$viewer" :window="$window" wire:key="…" />
--}}
@props([
    'task',
    'viewer',
    'window',
    'showAssignees' => true,
])

@php
    $isCompleted = $task->status === App\Enums\TaskStatus::Completed;
    $isOverdue = $window->isOverdue($task);
@endphp

<div
    {{ $attributes->class('flex flex-wrap items-center gap-x-3 gap-y-1.5 px-2 py-2.5 hover:bg-zinc-50 dark:hover:bg-white/[0.03]') }}
    data-task-row="{{ $task->id }}"
>
    <div class="flex min-w-0 flex-1 basis-64 items-start gap-2.5">
        <span class="mt-px shrink-0 text-zinc-300 dark:text-zinc-600">
            @if ($isCompleted)
                <flux:icon.check-circle variant="solid" class="size-5 text-green-600 dark:text-green-400" />
                <span class="sr-only">{{ __('Completed:') }}</span>
            @else
                <span class="block size-5 rounded-full border-2 border-current" aria-hidden="true"></span>
            @endif
        </span>

        <div class="min-w-0">
            <a
                href="{{ route('projects.tasks.show', [$task->project, $task]) }}"
                wire:navigate
                @class([
                    'block truncate text-sm font-medium hover:underline',
                    'text-zinc-800 dark:text-white' => ! $isCompleted,
                    'text-zinc-500 line-through dark:text-zinc-400' => $isCompleted,
                ])
            >{{ $task->title }}</a>

            <p class="truncate text-xs text-zinc-500 dark:text-zinc-400" data-test="task-location">
                {{ $task->project->name }}
                <span aria-hidden="true">›</span><span class="sr-only">,</span>
                {{ $task->taskList->name }}
            </p>
        </div>
    </div>

    <div class="flex flex-wrap items-center gap-2 ps-7.5 sm:ms-auto sm:ps-0">
        @if ($showAssignees)
            <x-projects.people :people="$task->assignees" :viewer="$viewer" :limit="3" />
        @endif

        @if ($task->due_on)
            <span
                @class([
                    'inline-flex items-center gap-1 text-xs tabular-nums',
                    'font-medium text-red-600 dark:text-red-400' => $isOverdue,
                    'text-zinc-500 dark:text-zinc-400' => ! $isOverdue,
                ])
                data-test="due-on"
                @if ($isOverdue) data-overdue @endif
            >
                <flux:icon.calendar variant="micro" />
                <time datetime="{{ $task->due_on->toDateString() }}">{{ $task->due_on->format($task->due_on->year === $window->today->year ? 'M j' : 'M j, Y') }}</time>
                @if ($isOverdue)
                    <span class="sr-only">{{ __('(overdue)') }}</span>
                @endif
            </span>
        @endif

        <flux:badge size="sm" :color="$task->priority->color()" data-test="priority">{{ $task->priority->label() }}</flux:badge>

        <flux:badge size="sm" :color="$task->status->color()" data-test="status">{{ $task->status->label() }}</flux:badge>
    </div>
</div>
