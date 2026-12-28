{{--
    One task in the project's task list. The page loads everything it shows: `assignees` (already limited to people
    the viewer may see), `tags`, and the viewer-scoped `visible_comments_count` and `visible_attachments_count`.

    The title is a plain link carrying `data-task-link`; resources/js/task-panel.js intercepts it to open the flyout,
    so never add a click handler to it. The comment count links
    to the task's comments the same way (#feed). `$canManage` (admins) adds the drag handle, the clickable completion circle
    and the hidden-flag indicators.

    `$actions` (App\Actions\Tasks\TaskRowActions) is what the viewer may do from the row. The due date, assignees,
    priority and status the viewer may change become buttons (`data-inline-edit`), tags they may manage get a × on hover
    (`data-remove-tag`), and the round "‹" button (`data-row-actions`) opens the quick-actions toolbar. The row only
    carries these attributes: resources/js/inline-editing.js (on the page's list) handles them, and the inline editor
    loads each field's options only once it is opened.

    Usage: <x-projects.task-row :task="$task" :project="$project" :viewer="$viewer" :can-manage="true" :actions="[…]" wire:key="…" />
--}}
@props([
    'task',
    'project',
    'viewer',
    'canManage' => false,
    'actions' => [],
])

@php
    $isCompleted = $task->status === App\Enums\TaskStatus::Completed;
    $isOverdue = ! $isCompleted
        && $task->due_on !== null
        && $task->due_on->toDateString() < now($viewer->timezone)->toDateString();
    $canEdit = fn (string $field): bool => in_array($field, $actions, true);
    $editableCell = 'rounded-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent';
@endphp

<div
    {{ $attributes->class('group relative flex flex-wrap items-center gap-x-3 gap-y-1.5 border-b border-zinc-100 py-2 ps-2 pe-10 last:border-b-0 hover:bg-zinc-50 dark:border-white/5 dark:hover:bg-white/[0.03]') }}
    data-task-row="{{ $task->id }}"
>
    <div class="flex min-w-0 flex-1 basis-64 items-center gap-2">
        @if ($canManage)
            <span wire:sort:handle class="-ms-1 cursor-grab text-zinc-300 active:cursor-grabbing sm:opacity-0 sm:group-hover:opacity-100 dark:text-zinc-600" aria-hidden="true">
                <flux:icon.bars-2 variant="micro" />
            </span>

            <button
                type="button"
                wire:click="toggleComplete({{ $task->id }})"
                class="shrink-0 rounded-full text-zinc-400 hover:text-green-600 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent dark:text-zinc-500 dark:hover:text-green-400"
                aria-label="{{ $isCompleted ? __('Mark :title as not started', ['title' => $task->title]) : __('Mark :title as completed', ['title' => $task->title]) }}"
                aria-pressed="{{ $isCompleted ? 'true' : 'false' }}"
                data-test="complete-task-{{ $task->id }}"
            >
                @if ($isCompleted)
                    <flux:icon.check-circle variant="solid" class="size-5 text-green-600 dark:text-green-400" />
                @else
                    <span class="block size-5 rounded-full border-2 border-current"></span>
                @endif
            </button>
        @else
            <span class="shrink-0 text-zinc-300 dark:text-zinc-600" aria-hidden="true">
                @if ($isCompleted)
                    <flux:icon.check-circle variant="solid" class="size-5 text-green-600 dark:text-green-400" />
                @else
                    <span class="block size-5 rounded-full border-2 border-current"></span>
                @endif
            </span>
        @endif

        <a
            href="{{ route('projects.tasks.show', [$project, $task]) }}"
            data-task-link="{{ $task->id }}"
            @class([
                'min-w-0 truncate text-sm font-medium hover:underline',
                'text-zinc-800 dark:text-white' => ! $isCompleted,
                'text-zinc-500 line-through dark:text-zinc-400' => $isCompleted,
            ])
        >{{ $task->title }}</a>

        @if ($canManage)
            <x-projects.hidden-flags :record="$task" />
        @endif

        @if ($task->visible_comments_count > 0)
            <a
                href="{{ route('projects.tasks.show', [$project, $task]) }}#feed"
                data-task-link="{{ $task->id }}"
                class="inline-flex shrink-0 items-center gap-0.5 rounded-md text-xs text-zinc-500 tabular-nums hover:text-zinc-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent dark:text-zinc-400 dark:hover:text-white"
                title="{{ __('Go to comments') }}"
                data-test="comment-count"
            >
                <flux:icon.chat-bubble-left variant="micro" />
                <span class="sr-only">{{ __('Comments:') }}</span>{{ $task->visible_comments_count }}
            </a>
        @endif

        @if ($task->visible_attachments_count > 0)
            <span class="inline-flex shrink-0 items-center gap-0.5 text-xs text-zinc-500 tabular-nums dark:text-zinc-400" data-test="attachment-count">
                <flux:icon.paper-clip variant="micro" />
                <span class="sr-only">{{ __('Files:') }}</span>{{ $task->visible_attachments_count }}
            </span>
        @endif
    </div>

    <div class="flex flex-wrap items-center gap-2 ps-7 sm:ms-auto sm:ps-0">
        @foreach ($task->tags as $tag)
            <flux:badge size="sm" :color="$tag->color" wire:key="task-{{ $task->id }}-tag-{{ $tag->id }}">
                {{ $tag->name }}

                @if ($canEdit('tags'))
                    {{-- The × shows on hover and keyboard focus; styled in resources/css/app.css. --}}
                    <button type="button" aria-label="{{ __('Remove tag :tag', ['tag' => $tag->name]) }}" data-remove-tag="{{ $tag->id }}"></button>
                @endif
            </flux:badge>
        @endforeach

        @if ($task->assignees->isNotEmpty())
            @if ($canEdit('assignees'))
                <button type="button" class="{{ $editableCell }}" aria-label="{{ __('Change assignees') }}" aria-haspopup="dialog" data-inline-edit="assignees">
                    <x-projects.people :people="$task->assignees" :viewer="$viewer" :limit="3" />
                </button>
            @else
                <x-projects.people :people="$task->assignees" :viewer="$viewer" :limit="3" />
            @endif
        @endif

        @if ($task->due_on)
            @php
                $dueTag = $canEdit('due_on') ? 'button' : 'span';
            @endphp

            <{{ $dueTag }}
                @if ($canEdit('due_on'))
                    type="button"
                    aria-haspopup="dialog"
                    aria-label="{{ __('Due date: :date', ['date' => $task->due_on->format('M j, Y')]) }}"
                    data-inline-edit="due_on"
                @endif
                @class([
                    'inline-flex items-center gap-1 text-xs tabular-nums',
                    'font-medium text-red-600 dark:text-red-400' => $isOverdue,
                    'text-zinc-500 dark:text-zinc-400' => ! $isOverdue,
                    $editableCell.' -mx-1 px-1 py-0.5 hover:bg-zinc-800/5 hover:text-zinc-800 dark:hover:bg-white/10 dark:hover:text-white' => $canEdit('due_on'),
                ])
                data-test="due-on"
                @if ($isOverdue) data-overdue @endif
            >
                <flux:icon.calendar variant="micro" />
                <time datetime="{{ $task->due_on->toDateString() }}">{{ $task->due_on->format($task->due_on->isCurrentYear() ? 'M j' : 'M j, Y') }}</time>
                @if ($isOverdue)
                    <span class="sr-only">{{ __('(overdue)') }}</span>
                @endif
            </{{ $dueTag }}>
        @endif

        @if ($canEdit('priority'))
            <flux:badge as="button" size="sm" :color="$task->priority->color()" :aria-label="__('Priority: :priority', ['priority' => $task->priority->label()])" aria-haspopup="dialog" data-inline-edit="priority" data-test="priority">{{ $task->priority->label() }}</flux:badge>
        @else
            <flux:badge size="sm" :color="$task->priority->color()" data-test="priority">{{ $task->priority->label() }}</flux:badge>
        @endif

        @if ($canEdit('status'))
            <flux:badge as="button" size="sm" :color="$task->status->color()" :aria-label="__('Status: :status', ['status' => $task->status->label()])" aria-haspopup="dialog" data-inline-edit="status" data-test="status">{{ $task->status->label() }}</flux:badge>
        @else
            <flux:badge size="sm" :color="$task->status->color()" data-test="status">{{ $task->status->label() }}</flux:badge>
        @endif
    </div>

    @if ($actions !== [])
        {{-- The round "‹" button, styled (icon included) in resources/css/app.css so every row's markup stays small. --}}
        <button
            type="button"
            aria-label="{{ __('Quick actions for :title', ['title' => $task->title]) }}"
            aria-haspopup="true"
            x-bind:aria-expanded="toolbarTaskId === {{ $task->id }}"
            data-row-actions="{{ implode(' ', $actions) }}"
        ></button>
    @endif
</div>
