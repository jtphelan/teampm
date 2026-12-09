<?php

use App\Actions\Activity\ActivityFeed;
use App\Actions\Activity\ActivityPage;
use App\Enums\ActivityCategory;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/*
 * A task's history in the flyout: the changes to the task itself (ActivityCategory::Tasks) that the viewer may see,
 * newest first. Comments, files and time have their own sections. It stays collapsed until opened, so opening a task
 * runs no history query, and re-renders whenever the task is changed (task-updated).
 */
new class extends Component
{
    public Task $task;

    public bool $expanded = false;

    #[Locked]
    public int $pages = 1;

    public function mount(Task $task): void
    {
        Gate::authorize('view', $task);

        $this->task = $task;
    }

    /**
     * The history while it is open and the task is still visible to the viewer; null otherwise.
     */
    #[Computed]
    public function feed(): ?ActivityPage
    {
        if (! $this->expanded) {
            return null;
        }

        $viewer = $this->viewer();
        $task = Task::query()->visibleTo($viewer)->whereKey($this->task->getKey())->first();

        return $task === null ? null : app(ActivityFeed::class)->forTask($viewer, $task, ActivityCategory::Tasks, $this->pages);
    }

    public function toggle(): void
    {
        $this->expanded = ! $this->expanded;
        $this->pages = 1;
    }

    public function loadMore(): void
    {
        $this->pages = min($this->pages + 1, ActivityFeed::MAX_PAGES);
    }

    /**
     * Re-render after the task changes, so the new activity shows.
     */
    #[On('task-updated')]
    public function refreshHistory(): void
    {
        unset($this->feed);
    }

    private function viewer(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
};
?>

<section class="space-y-3" data-test="task-history">
    <div class="flex items-center justify-between gap-2">
        <flux:heading size="lg" level="3">{{ __('History') }}</flux:heading>

        <flux:button
            size="sm"
            variant="ghost"
            wire:click="toggle"
            :icon-trailing="$expanded ? 'chevron-up' : 'chevron-down'"
            aria-expanded="{{ $expanded ? 'true' : 'false' }}"
            data-test="task-history-toggle"
        >{{ $expanded ? __('Hide history') : __('Show history') }}</flux:button>
    </div>

    @if ($expanded)
        @php
            $viewer = auth()->user();
            $feed = $this->feed;
        @endphp

        @if ($feed === null || $feed->activities->isEmpty())
            <flux:text data-test="task-history-empty">{{ __('No history yet.') }}</flux:text>
        @else
            <ul class="divide-y divide-zinc-100 dark:divide-white/5" data-test="task-history-list">
                @foreach ($feed->activities as $activity)
                    <x-activity.item :activity="$activity" :viewer="$viewer" :tags="$feed->tags" :show-task="false" wire:key="task-history-{{ $activity->id }}" />
                @endforeach
            </ul>

            @if ($feed->hasMore && $pages < App\Actions\Activity\ActivityFeed::MAX_PAGES)
                <flux:button size="sm" variant="ghost" wire:click="loadMore" data-test="task-history-load-more">{{ __('Load more') }}</flux:button>
            @endif
        @endif
    @endif
</section>
