{{--
    One comment the viewer was notified about (App\Actions\Dashboard\NotifiedComments), linking to its task. The
    author goes through <x-user-chip>, so people the viewer can't see stay masked. Only admins, who see both sides,
    get the side badge.

    Usage: <x-dashboard.notification :comment="$comment" :viewer="$viewer" wire:key="…" />
--}}
@props([
    'comment',
    'viewer',
])

@php
    $isUnread = $comment->notification_read_at === null;
@endphp

<a
    href="{{ route('projects.tasks.show', ['project' => $comment->task->project_id, 'task' => $comment->task_id]) }}"
    wire:navigate
    {{ $attributes->class([
        'flex flex-col gap-1 px-2 py-2.5 hover:bg-zinc-50 dark:hover:bg-white/[0.03]',
    ]) }}
    data-comment="{{ $comment->id }}"
    data-test="dashboard-notification"
    @if ($isUnread) data-unread @endif
>
    <span class="flex min-w-0 items-center gap-2">
        @if ($isUnread)
            <span class="size-1.5 shrink-0 rounded-full bg-blue-500" aria-hidden="true"></span>
            <span class="sr-only">{{ __('Unread:') }}</span>
        @endif

        <x-user-chip :user="$comment->author" :viewer="$viewer" class="min-w-0" />

        @if ($viewer->isAdmin())
            <x-side-badge :side="$comment->side" class="shrink-0" />
        @endif

        <time datetime="{{ $comment->created_at?->toIso8601String() }}" class="ms-auto shrink-0 text-xs text-zinc-500 dark:text-zinc-400">{{ $comment->created_at?->diffForHumans(short: true) }}</time>
    </span>

    <span class="truncate text-sm font-medium text-zinc-800 dark:text-white">{{ $comment->task->title }}</span>

    <span class="line-clamp-2 text-sm text-zinc-500 dark:text-zinc-400">{{ \Illuminate\Support\Str::limit($comment->body_text, 160) }}</span>
</a>
