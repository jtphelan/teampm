{{--
    One activity in a feed (App\Actions\Activity\ActivityFeed): who did what, when, and to which task. The activity
    was already filtered for the viewer (Activity::visibleTo); everything named here (titles, list and file names,
    comment excerpts) comes from the live records the feed eager-loaded, never from the activity itself. People go
    through <x-user-chip>, so anyone the viewer can't see stays masked. Only admins see audience badges.

    Usage: <x-activity.item :activity="$activity" :viewer="$viewer" :tags="$feed->tags" :show-task="true" />
--}}
@props([
    'activity',
    'viewer',
    'tags',
    'showTask' => true,
])

@php
    $type = $activity->type;
    $task = $activity->task;
    $at = $activity->created_at->setTimezone($viewer->timezone);
    $showsAudience = $viewer->isAdmin() && $activity->audience !== App\Enums\AttachmentAudience::Both && $type !== App\Enums\ActivityType::TimeLogged;
    $duration = function (?int $minutes): string {
        $parts = App\Actions\Time\Duration::split((int) $minutes);

        return trim(($parts['hours'] > 0 ? $parts['hours'].'h ' : '').($parts['minutes'] > 0 || $parts['hours'] === 0 ? $parts['minutes'].'m' : ''));
    };
    $taskHash = match ($type) {
        App\Enums\ActivityType::CommentPosted => '#comments',
        App\Enums\ActivityType::FileUploaded => '#files',
        App\Enums\ActivityType::TimeLogged => '#time',
        default => '',
    };
    $muted = 'text-zinc-600 dark:text-zinc-300';
@endphp

<li {{ $attributes->class('flex gap-3 py-3') }} data-activity="{{ $activity->id }}" data-activity-type="{{ $type->value }}" data-test="activity">
    <span class="mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-full bg-zinc-100 dark:bg-white/10" aria-hidden="true">
        <flux:icon :name="$type->icon()" variant="micro" class="text-zinc-500 dark:text-zinc-400" />
    </span>

    <div class="min-w-0 flex-1 space-y-1">
        <div class="flex flex-wrap items-center gap-x-1.5 gap-y-1 text-sm">
            <x-user-chip :user="$activity->actor" :viewer="$viewer" size="xs" class="min-w-0" />

            @switch ($type)
                @case (App\Enums\ActivityType::TaskCreated)
                    <span class="{{ $muted }}">{{ __('created the task') }}</span>
                    @break

                @case (App\Enums\ActivityType::TaskRenamed)
                    <span class="{{ $muted }}">{{ __('renamed the task') }}</span>
                    @break

                @case (App\Enums\ActivityType::TaskDescriptionUpdated)
                    <span class="{{ $muted }}">{{ __('updated the description') }}</span>
                    @break

                @case (App\Enums\ActivityType::TaskStatusChanged)
                    @php($change = $activity->statusChange())
                    <span class="{{ $muted }}">{{ __('changed the status') }}</span>
                    @if ($change['from'])
                        <span class="{{ $muted }}">{{ __('from') }}</span>
                        <flux:badge size="sm" :color="$change['from']->color()">{{ $change['from']->label() }}</flux:badge>
                    @endif
                    @if ($change['to'])
                        <span class="{{ $muted }}">{{ __('to') }}</span>
                        <flux:badge size="sm" :color="$change['to']->color()">{{ $change['to']->label() }}</flux:badge>
                    @endif
                    @break

                @case (App\Enums\ActivityType::TaskCompleted)
                    <span class="{{ $muted }}">{{ __('completed the task') }}</span>
                    @break

                @case (App\Enums\ActivityType::TaskReopened)
                    @php($change = $activity->statusChange())
                    <span class="{{ $muted }}">{{ __('reopened the task') }}</span>
                    @if ($change['to'])
                        <span class="{{ $muted }}">{{ __('as') }}</span>
                        <flux:badge size="sm" :color="$change['to']->color()">{{ $change['to']->label() }}</flux:badge>
                    @endif
                    @break

                @case (App\Enums\ActivityType::TaskPriorityChanged)
                    @php($change = $activity->priorityChange())
                    <span class="{{ $muted }}">{{ __('changed the priority') }}</span>
                    @if ($change['from'])
                        <span class="{{ $muted }}">{{ __('from') }}</span>
                        <flux:badge size="sm" :color="$change['from']->color()">{{ $change['from']->label() }}</flux:badge>
                    @endif
                    @if ($change['to'])
                        <span class="{{ $muted }}">{{ __('to') }}</span>
                        <flux:badge size="sm" :color="$change['to']->color()">{{ $change['to']->label() }}</flux:badge>
                    @endif
                    @break

                @case (App\Enums\ActivityType::TaskDueDateChanged)
                    @php($change = $activity->dueDateChange())
                    @if ($change['to'])
                        <span class="{{ $muted }}">{{ __('set the due date to') }}</span>
                        <span class="font-medium text-zinc-800 dark:text-white">{{ $change['to']->format('M j, Y') }}</span>
                    @else
                        <span class="{{ $muted }}">{{ __('removed the due date') }}</span>
                    @endif
                    @break

                @case (App\Enums\ActivityType::TaskEstimateChanged)
                    @php($change = $activity->estimateChange())
                    @if ($change['to'])
                        <span class="{{ $muted }}">{{ __('set the estimate to') }}</span>
                        <span class="font-medium text-zinc-800 dark:text-white">{{ $duration($change['to']) }}</span>
                    @else
                        <span class="{{ $muted }}">{{ __('removed the estimate') }}</span>
                    @endif
                    @break

                @case (App\Enums\ActivityType::TaskMoved)
                    <span class="{{ $muted }}">{{ __('moved the task to') }}</span>
                    @if ($activity->taskList)
                        <flux:link :href="route('projects.task-lists.show', [$activity->project_id, $activity->taskList])" wire:navigate class="font-medium" data-task-list="{{ $activity->taskList->id }}">{{ $activity->taskList->name }}</flux:link>
                    @endif
                    @break

                @case (App\Enums\ActivityType::TaskVisibilityChanged)
                @case (App\Enums\ActivityType::TaskListVisibilityChanged)
                    @php($hidden = $activity->hiddenChanges())
                    <span class="{{ $muted }}">
                        {{ collect($hidden)->map(fn (bool $isHidden, string $flag): string => match ([$flag, $isHidden]) {
                            ['hidden_from_clients', true] => __('hid it from clients'),
                            ['hidden_from_clients', false] => __('showed it to clients'),
                            ['hidden_from_subcontractors', true] => __('hid it from subcontractors'),
                            default => __('showed it to subcontractors'),
                        })->join(__(' and ')) }}
                    </span>
                    @break

                @case (App\Enums\ActivityType::TaskAssigned)
                @case (App\Enums\ActivityType::TaskUnassigned)
                    <span class="{{ $muted }}">{{ $type === App\Enums\ActivityType::TaskAssigned ? __('assigned') : __('unassigned') }}</span>
                    @if ($activity->assignee)
                        <x-user-chip :user="$activity->assignee" :viewer="$viewer" size="xs" class="min-w-0" />
                    @endif
                    @break

                @case (App\Enums\ActivityType::TaskTagsChanged)
                    @php($added = collect($activity->tagIds('added'))->map(fn (int $id) => $tags->get($id))->filter())
                    @php($removed = collect($activity->tagIds('removed'))->map(fn (int $id) => $tags->get($id))->filter())
                    @if ($added->isEmpty() && $removed->isEmpty())
                        <span class="{{ $muted }}">{{ __('changed the tags') }}</span>
                    @endif
                    @if ($added->isNotEmpty())
                        <span class="{{ $muted }}">{{ __('added') }}</span>
                        @foreach ($added as $tag)
                            <flux:badge size="sm" :color="$tag->color" wire:key="activity-{{ $activity->id }}-added-{{ $tag->id }}">{{ $tag->name }}</flux:badge>
                        @endforeach
                    @endif
                    @if ($removed->isNotEmpty())
                        <span class="{{ $muted }}">{{ $added->isNotEmpty() ? __('and removed') : __('removed') }}</span>
                        @foreach ($removed as $tag)
                            <flux:badge size="sm" :color="$tag->color" wire:key="activity-{{ $activity->id }}-removed-{{ $tag->id }}">{{ $tag->name }}</flux:badge>
                        @endforeach
                    @endif
                    @break

                @case (App\Enums\ActivityType::TaskDeleted)
                    <span class="{{ $muted }}">{{ __('deleted the task') }}</span>
                    @break

                @case (App\Enums\ActivityType::TaskRestored)
                    <span class="{{ $muted }}">{{ __('restored the task') }}</span>
                    @break

                @case (App\Enums\ActivityType::CommentPosted)
                    <span class="{{ $muted }}">{{ __('commented') }}</span>
                    @break

                @case (App\Enums\ActivityType::FileUploaded)
                    <span class="{{ $muted }}">{{ __('uploaded') }}</span>
                    @if ($activity->attachment)
                        <flux:link :href="route('attachments.show', $activity->attachment)" class="min-w-0 truncate font-medium" data-attachment="{{ $activity->attachment->id }}">{{ $activity->attachment->original_name }}</flux:link>
                        @if ($activity->attachment->task_id === null)
                            <span class="{{ $muted }}">{{ __('to') }}</span>
                            <flux:link :href="route('projects.files', $activity->project_id)" wire:navigate class="font-medium">{{ __('project files') }}</flux:link>
                        @endif
                    @endif
                    @break

                @case (App\Enums\ActivityType::TimeLogged)
                    <span class="{{ $muted }}">{{ __('logged') }}</span>
                    @if ($activity->timeEntry)
                        <span class="font-medium text-zinc-800 dark:text-white" data-test="activity-minutes">{{ $duration($activity->timeEntry->minutes) }}</span>
                    @endif
                    @break

                @case (App\Enums\ActivityType::NotebookCreated)
                @case (App\Enums\ActivityType::NotebookUpdated)
                    <span class="{{ $muted }}">{{ $type === App\Enums\ActivityType::NotebookCreated ? __('created the notebook') : __('updated the notebook') }}</span>
                    @if ($activity->notebook)
                        <flux:link :href="route('projects.notebooks.show', [$activity->project_id, $activity->notebook])" wire:navigate class="min-w-0 truncate font-medium" data-notebook="{{ $activity->notebook->id }}">{{ $activity->notebook->title }}</flux:link>
                    @endif
                    @break

                @case (App\Enums\ActivityType::TaskListCreated)
                @case (App\Enums\ActivityType::TaskListRenamed)
                    <span class="{{ $muted }}">{{ $type === App\Enums\ActivityType::TaskListCreated ? __('created the list') : __('renamed the list to') }}</span>
                    @if ($activity->taskList)
                        <flux:link :href="route('projects.task-lists.show', [$activity->project_id, $activity->taskList])" wire:navigate class="font-medium" data-task-list="{{ $activity->taskList->id }}">{{ $activity->taskList->name }}</flux:link>
                    @endif
                    @break
            @endswitch

            @if ($type === App\Enums\ActivityType::TaskListVisibilityChanged && $activity->taskList)
                <flux:link :href="route('projects.task-lists.show', [$activity->project_id, $activity->taskList])" wire:navigate class="font-medium" data-task-list="{{ $activity->taskList->id }}">{{ $activity->taskList->name }}</flux:link>
            @endif

            @if ($showsAudience)
                <x-audience-badge :audience="$activity->audience" />
            @endif

            <flux:tooltip :content="$at->format('M j, Y g:i A T')">
                <time datetime="{{ $at->toIso8601String() }}" tabindex="0" class="ms-auto shrink-0 text-xs text-zinc-500 dark:text-zinc-400">{{ $at->diffForHumans(short: true) }}</time>
            </flux:tooltip>
        </div>

        @if ($showTask && $task)
            <div class="flex min-w-0 items-center gap-2 text-sm">
                @if ($task->trashed())
                    <span class="truncate text-zinc-500 line-through dark:text-zinc-400">{{ $task->title }}</span>
                    <flux:badge size="sm" color="red">{{ __('Deleted') }}</flux:badge>
                @else
                    <flux:link
                        :href="route('projects.tasks.show', [$task->project_id, $task->id]).$taskHash"
                        wire:navigate
                        variant="ghost"
                        class="truncate font-medium"
                        data-task-link="{{ $task->id }}"
                    >{{ $task->title }}</flux:link>
                @endif
            </div>
        @endif

        @if ($type === App\Enums\ActivityType::CommentPosted && $activity->comment)
            <div class="flex items-start gap-2 text-sm text-zinc-500 dark:text-zinc-400" data-comment="{{ $activity->comment->id }}">
                @if ($activity->comment->body_text !== '')
                    <p class="line-clamp-2 min-w-0">{{ \Illuminate\Support\Str::limit($activity->comment->body_text, 160) }}</p>
                @endif
                @if ($activity->comment->visible_attachments_count > 0)
                    <span class="inline-flex shrink-0 items-center gap-1">
                        <flux:icon.paper-clip variant="micro" />
                        <span>{{ trans_choice(':count file|:count files', $activity->comment->visible_attachments_count) }}</span>
                    </span>
                @endif
            </div>
        @endif
    </div>
</li>
