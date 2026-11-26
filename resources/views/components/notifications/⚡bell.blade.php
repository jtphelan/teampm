<?php

use App\Models\Comment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Isolate;
use Livewire\Attributes\On;
use Livewire\Component;

/*
 * The in-app notification bell, backed by comment_recipients: the comments the viewer was chosen to be notified
 * about. Only comments still visible to the viewer (Comment::visibleTo) are listed or counted.
 */
new #[Isolate] class extends Component
{
    /**
     * The most notifications the dropdown lists.
     */
    public const int LIMIT = 15;

    /**
     * The latest notified comments, each with its comment_recipients row id and read time.
     *
     * @return Collection<int, Comment>
     */
    #[Computed]
    public function notifications(): Collection
    {
        return $this->notifiedComments()
            ->select('comments.*', 'comment_recipients.id as notification_id', 'comment_recipients.read_at as notification_read_at')
            ->with(['author', 'task'])
            ->orderByDesc('comment_recipients.created_at')
            ->orderByDesc('comment_recipients.id')
            ->limit(self::LIMIT)
            ->get();
    }

    #[Computed]
    public function unreadCount(): int
    {
        return $this->notifiedComments()->whereNull('comment_recipients.read_at')->count();
    }

    /**
     * Mark one notification read and go to its task.
     */
    public function open(int $notificationId): void
    {
        $comment = $this->notifiedComments()
            ->where('comment_recipients.id', $notificationId)
            ->select('comments.*')
            ->first();

        abort_if($comment === null, 404);
        Gate::forUser($this->viewer())->authorize('view', $comment);

        DB::table('comment_recipients')
            ->where('id', $notificationId)
            ->where('user_id', $this->viewer()->getKey())
            ->whereNull('read_at')
            ->update(['read_at' => now(), 'updated_at' => now()]);

        $this->redirectRoute('projects.tasks.show', [
            'project' => $comment->task->project_id,
            'task' => $comment->task_id,
        ], navigate: true);
    }

    /**
     * Re-render with fresh counts once another component (such as an opened comment thread) marks notifications read.
     */
    #[On('notifications-read')]
    public function refreshNotifications(): void
    {
        unset($this->notifications, $this->unreadCount);
    }

    public function markAllRead(): void
    {
        DB::table('comment_recipients')
            ->where('user_id', $this->viewer()->getKey())
            ->whereNull('read_at')
            ->update(['read_at' => now(), 'updated_at' => now()]);
    }

    /**
     * The viewer's notified comments that are still visible to them.
     *
     * @return Builder<Comment>
     */
    private function notifiedComments(): Builder
    {
        $viewer = $this->viewer();

        return Comment::query()
            ->visibleTo($viewer)
            ->join('comment_recipients', 'comment_recipients.comment_id', '=', 'comments.id')
            ->where('comment_recipients.user_id', $viewer->getKey());
    }

    private function viewer(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
};
?>

<div wire:poll.60s.visible data-test="notifications">
    <flux:dropdown position="bottom" align="end">
        <flux:button
            variant="ghost"
            size="sm"
            square
            class="relative"
            :aria-label="$this->unreadCount > 0 ? __('Notifications, :count unread', ['count' => $this->unreadCount]) : __('Notifications')"
            data-test="notifications-bell"
        >
            <flux:icon.bell variant="mini" />

            @if ($this->unreadCount > 0)
                <span
                    class="absolute -end-1 -top-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-red-500 px-1 text-[10px] font-semibold leading-none text-white tabular-nums"
                    data-test="notifications-unread-count"
                >{{ $this->unreadCount > 99 ? '99+' : $this->unreadCount }}</span>
            @endif
        </flux:button>

        <flux:popover class="w-80 p-0">
            <div class="flex items-center justify-between gap-2 px-3 py-2">
                <flux:heading size="sm">{{ __('Notifications') }}</flux:heading>

                @if ($this->unreadCount > 0)
                    <flux:button variant="subtle" size="xs" wire:click="markAllRead" data-test="notifications-mark-all-read">
                        {{ __('Mark all read') }}
                    </flux:button>
                @endif
            </div>

            <flux:separator variant="subtle" />

            @if ($this->notifications->isEmpty())
                <flux:text class="px-3 py-4">{{ __('You have no notifications.') }}</flux:text>
            @else
                <ul class="max-h-96 overflow-y-auto py-1">
                    @foreach ($this->notifications as $comment)
                        @php($isUnread = $comment->notification_read_at === null)

                        <li wire:key="notification-{{ $comment->notification_id }}">
                            <a
                                href="{{ route('projects.tasks.show', ['project' => $comment->task->project_id, 'task' => $comment->task_id]) }}"
                                wire:click.prevent="open({{ $comment->notification_id }})"
                                @class([
                                    'flex flex-col gap-1 px-3 py-2 hover:bg-zinc-100 dark:hover:bg-zinc-700/50',
                                    'bg-zinc-50 dark:bg-zinc-700/25' => $isUnread,
                                ])
                                data-test="notification"
                                @if ($isUnread) data-unread @endif
                            >
                                <span class="flex min-w-0 items-center gap-2">
                                    <x-user-chip :user="$comment->author" :viewer="auth()->user()" class="flex-1" />
                                    <x-side-badge :side="$comment->side" />
                                </span>

                                <span class="truncate text-sm text-zinc-700 dark:text-zinc-200">{{ $comment->task->title }}</span>

                                <span class="flex items-center gap-1.5 text-xs text-zinc-500 dark:text-zinc-400">
                                    @if ($isUnread)
                                        <span class="size-1.5 rounded-full bg-blue-500" aria-hidden="true"></span>
                                    @endif
                                    <time datetime="{{ $comment->created_at?->toIso8601String() }}">{{ $comment->created_at?->diffForHumans() }}</time>
                                </span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </flux:popover>
    </flux:dropdown>
</div>
