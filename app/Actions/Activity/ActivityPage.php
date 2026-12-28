<?php

namespace App\Actions\Activity;

use App\Models\Activity;
use App\Models\Tag;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * One load of an activity feed: its activities (newest first), whether older ones exist, and the tags its tag changes
 * may name (only tags the viewer may use; Tag::usableBy).
 */
final readonly class ActivityPage
{
    /**
     * @param  Collection<int, Activity>  $activities
     * @param  Collection<int, Tag>  $tags  keyed by id
     */
    public function __construct(
        public Collection $activities,
        public bool $hasMore,
        public Collection $tags,
    ) {}

    /**
     * The activities grouped by the day they happened in the given timezone, newest day first.
     *
     * @return list<array{date: CarbonImmutable, activities: list<Activity>}>
     */
    public function days(string $timezone): array
    {
        $days = [];

        foreach ($this->activities as $activity) {
            $date = CarbonImmutable::instance($activity->created_at)->setTimezone($timezone)->startOfDay();
            $key = $date->toDateString();

            $days[$key] ??= ['date' => $date, 'activities' => []];
            $days[$key]['activities'][] = $activity;
        }

        return array_values($days);
    }
}
