<?php

use App\Actions\Activity\ActivityFeed;
use App\Actions\Activity\ActivityPage;
use App\Enums\ActivityCategory;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
 * Everything that happened in a project that the viewer may see (App\Actions\Activity\ActivityFeed, through
 * Activity::visibleTo), newest first and grouped by day in the viewer's timezone, with a category filter.
 */
new class extends Component
{
    public Project $project;

    #[Url(except: '')]
    public string $category = '';

    #[Locked]
    public int $pages = 1;

    public function mount(Project $project): void
    {
        Gate::authorize('view', $project);

        $this->project = $project;
    }

    public function render(): View
    {
        return $this->view()->title(__('Activity').' - '.$this->project->name);
    }

    /**
     * @return list<ActivityCategory>
     */
    #[Computed]
    public function categories(): array
    {
        return app(ActivityFeed::class)->categories($this->viewer());
    }

    #[Computed]
    public function feed(): ActivityPage
    {
        return app(ActivityFeed::class)->forProject($this->viewer(), $this->project, $this->selectedCategory(), $this->pages);
    }

    public function updatedCategory(): void
    {
        $this->pages = 1;
    }

    public function loadMore(): void
    {
        $this->pages = min($this->pages + 1, ActivityFeed::MAX_PAGES);
    }

    /**
     * The chosen category, if it is one the viewer may filter by.
     */
    private function selectedCategory(): ?ActivityCategory
    {
        $category = ActivityCategory::tryFrom($this->category);

        return in_array($category, $this->categories, true) ? $category : null;
    }

    private function viewer(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
};
?>

<x-slot:breadcrumbs>
    <livewire:navigation.breadcrumbs :project="$project" section="activity" />
</x-slot:breadcrumbs>

<div class="mx-auto max-w-4xl space-y-8">
    @php
        $viewer = auth()->user();
        $feed = $this->feed;
        $today = now($viewer->timezone)->startOfDay();
    @endphp

    <div class="flex flex-wrap items-center justify-between gap-4">
        <div class="min-w-0">
            <flux:heading size="xl" level="1">{{ __('Activity') }}</flux:heading>
            <flux:subheading>{{ $project->name }}</flux:subheading>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('projects.show', $project)" wire:navigate>{{ __('Back to project') }}</flux:button>

            <flux:select wire:model.live="category" size="sm" :aria-label="__('Show')" class="w-full sm:w-44" data-test="activity-category">
                <flux:select.option value="">{{ __('All activity') }}</flux:select.option>
                @foreach ($this->categories as $categoryOption)
                    <flux:select.option :value="$categoryOption->value" wire:key="category-{{ $categoryOption->value }}">{{ __($categoryOption->label()) }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>
    </div>

    @if ($feed->activities->isEmpty())
        <flux:text data-test="activity-empty">{{ __('No activity yet.') }}</flux:text>
    @else
        <div class="space-y-8" data-test="activity-feed">
            @foreach ($feed->days($viewer->timezone) as $day)
                <section wire:key="activity-day-{{ $day['date']->toDateString() }}" data-test="activity-day">
                    <flux:heading level="2" class="border-b border-zinc-200 pb-2 dark:border-white/10">
                        @if ($day['date']->equalTo($today))
                            {{ __('Today') }}
                        @elseif ($day['date']->equalTo($today->subDay()))
                            {{ __('Yesterday') }}
                        @else
                            {{ $day['date']->format($day['date']->year === $today->year ? 'l, F j' : 'l, F j, Y') }}
                        @endif
                    </flux:heading>

                    <ul class="divide-y divide-zinc-100 dark:divide-white/5">
                        @foreach ($day['activities'] as $activity)
                            <x-activity.item :activity="$activity" :viewer="$viewer" :tags="$feed->tags" wire:key="activity-{{ $activity->id }}" />
                        @endforeach
                    </ul>
                </section>
            @endforeach
        </div>

        @if ($feed->hasMore && $pages < App\Actions\Activity\ActivityFeed::MAX_PAGES)
            <div class="flex justify-center">
                <flux:button size="sm" wire:click="loadMore" data-test="activity-load-more">{{ __('Load more') }}</flux:button>
            </div>
        @endif
    @endif
</div>
