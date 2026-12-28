<?php

namespace App\Actions\Activity;

use App\Enums\ActivityCategory;
use App\Enums\ActivityType;
use App\Models\Activity;
use App\Models\Attachment;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * The activity feeds: a project's, and a task's history. Only activities the viewer may see are listed
 * (Activity::visibleTo), newest first, with everything an item renders eager-loaded.
 */
class ActivityFeed
{
    /**
     * Activities per "Load more".
     */
    public const int PAGE_SIZE = 30;

    /**
     * The most pages one feed will load, so a feed never loads more than PAGE_SIZE × MAX_PAGES activities.
     */
    public const int MAX_PAGES = 20;

    /**
     * The latest activities in a project, optionally of one category.
     */
    public function forProject(User $viewer, Project $project, ?ActivityCategory $category = null, int $pages = 1): ActivityPage
    {
        return $this->page($viewer, Activity::query()->where('project_id', $project->getKey()), $category, $pages);
    }

    /**
     * The latest activities about one task, optionally of one category.
     */
    public function forTask(User $viewer, Task $task, ?ActivityCategory $category = null, int $pages = 1): ActivityPage
    {
        return $this->page($viewer, Activity::query()->where('task_id', $task->getKey()), $category, $pages);
    }

    /**
     * The categories the viewer may filter by: every one but Time for people who never see logged time.
     *
     * @return list<ActivityCategory>
     */
    public function categories(User $viewer): array
    {
        $seesTime = Gate::forUser($viewer)->allows('viewAny', TimeEntry::class);

        return array_values(array_filter(
            ActivityCategory::cases(),
            fn (ActivityCategory $category): bool => $category !== ActivityCategory::Time || $seesTime,
        ));
    }

    /**
     * @param  Builder<Activity>  $query
     */
    private function page(User $viewer, Builder $query, ?ActivityCategory $category, int $pages): ActivityPage
    {
        $limit = self::PAGE_SIZE * max(1, min($pages, self::MAX_PAGES));

        $activities = $query
            ->visibleTo($viewer)
            ->when($category !== null, fn (Builder $activities) => $activities->whereIn(
                'type',
                array_map(fn (ActivityType $type): string => $type->value, $category?->types() ?? []),
            ))
            ->with([
                'actor',
                'assignee',
                'task',
                'taskList',
                'attachment',
                'notebook',
                'timeEntry',
                'comment' => fn ($comments) => $comments->withCount([
                    'attachments as visible_attachments_count' => function (Builder $files) use ($viewer): void {
                        /** @var Builder<Attachment> $files */
                        $files->visibleTo($viewer);
                    },
                ]),
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $activities->count() > $limit;
        $activities = $activities->take($limit)->values();

        $tagIds = $activities
            ->filter(fn (Activity $activity): bool => $activity->type === ActivityType::TaskTagsChanged)
            ->flatMap(fn (Activity $activity): array => [...$activity->tagIds('added'), ...$activity->tagIds('removed')])
            ->unique()
            ->values()
            ->all();

        $tags = Tag::query()->usableBy($viewer)->whereKey($tagIds)->get()->keyBy('id');

        return new ActivityPage($activities, $hasMore, $tags);
    }
}
