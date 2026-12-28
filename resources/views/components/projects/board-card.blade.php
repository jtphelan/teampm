{{--
    One task on the project's board. The page loads everything it shows: `assignees` (already limited to people the
    viewer may see), `tags`, `taskList`, and the viewer-scoped `visible_comments_count` and `visible_attachments_count`.

    The title is the same plain link carrying `data-task-link` as a task row; resources/js/task-panel.js intercepts it to
    open the flyout, so never add a click handler to it. The comment count links to the task's comments the same way
    (#feed). `$draggable` (the page decides it from TaskPolicy) lets the whole card be dragged to another column and shows
    a grip as the hint; the links still open the flyout on a click. `$showList` adds the list's name, and `$canManage`
    (admins) the hidden-flag indicators.

    Usage: <x-projects.board-card :task="$task" :project="$project" :viewer="$viewer" :draggable="true" wire:key="…" />
--}}
@props([
    'task',
    'project',
    'viewer',
    'draggable' => false,
    'showList' => true,
    'canManage' => false,
])

@php
    $isOverdue = $task->isOverdueFor($viewer);
@endphp

<flux:kanban.card
    {{ $attributes->class(['group', 'cursor-grab active:cursor-grabbing' => $draggable]) }}
    data-task-card="{{ $task->id }}"
    :data-draggable="$draggable ? 'true' : null"
>
    <div class="flex items-start gap-1.5">
        @if ($draggable)
            <span
                class="-ms-1 mt-0.5 shrink-0 text-zinc-300 group-hover:text-zinc-500 dark:text-zinc-500 dark:group-hover:text-zinc-300"
                aria-hidden="true"
            >
                <flux:icon.bars-2 variant="micro" />
            </span>
        @endif

        <a
            href="{{ route('projects.tasks.show', [$project, $task]) }}"
            data-task-link="{{ $task->id }}"
            class="min-w-0 flex-1 text-sm font-medium break-words text-zinc-800 hover:underline dark:text-white"
        >{{ $task->title }}</a>

        @if ($canManage)
            <x-projects.hidden-flags :record="$task" />
        @endif
    </div>

    @if ($showList)
        <flux:text size="sm" class="mt-0.5 truncate" data-test="card-list">{{ $task->taskList->name }}</flux:text>
    @endif

    @if ($task->tags->isNotEmpty())
        <div class="mt-2 flex flex-wrap gap-1">
            @foreach ($task->tags as $tag)
                <flux:badge size="sm" :color="$tag->color" wire:key="board-task-{{ $task->id }}-tag-{{ $tag->id }}">{{ $tag->name }}</flux:badge>
            @endforeach
        </div>
    @endif

    <div class="mt-3 flex flex-wrap items-center gap-x-2 gap-y-1">
        <flux:badge size="sm" :color="$task->priority->color()" data-test="priority">{{ $task->priority->label() }}</flux:badge>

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
                <time datetime="{{ $task->due_on->toDateString() }}">{{ $task->due_on->format($task->due_on->isCurrentYear() ? 'M j' : 'M j, Y') }}</time>
                @if ($isOverdue)
                    <span class="sr-only">{{ __('(overdue)') }}</span>
                @endif
            </span>
        @endif

        @if ($task->visible_comments_count > 0)
            <a
                href="{{ route('projects.tasks.show', [$project, $task]) }}#feed"
                data-task-link="{{ $task->id }}"
                class="inline-flex items-center gap-0.5 rounded-md text-xs text-zinc-500 tabular-nums hover:text-zinc-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent dark:text-zinc-400 dark:hover:text-white"
                title="{{ __('Go to comments') }}"
                data-test="comment-count"
            >
                <flux:icon.chat-bubble-left variant="micro" />
                <span class="sr-only">{{ __('Comments:') }}</span>{{ $task->visible_comments_count }}
            </a>
        @endif

        @if ($task->visible_attachments_count > 0)
            <span class="inline-flex items-center gap-0.5 text-xs text-zinc-500 tabular-nums dark:text-zinc-400" data-test="attachment-count">
                <flux:icon.paper-clip variant="micro" />
                <span class="sr-only">{{ __('Files:') }}</span>{{ $task->visible_attachments_count }}
            </span>
        @endif

        <x-projects.people :people="$task->assignees" :viewer="$viewer" :limit="3" class="ms-auto" />
    </div>
</flux:kanban.card>
