<?php

namespace App\Actions\Dashboard;

use App\Enums\TaskStatus;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The active projects the viewer starred and may still see, most recently starred first.
 */
class StarredProjects
{
    /**
     * Each project comes with its company and the viewer-scoped `open_tasks_count`: only the tasks the viewer may see
     * (Task::visibleTo) that are not completed.
     *
     * @return Collection<int, Project>
     */
    public function latest(User $viewer, int $limit): Collection
    {
        $starredAt = DB::table('project_user')
            ->select('starred_at')
            ->whereColumn('project_user.project_id', 'projects.id')
            ->where('project_user.user_id', $viewer->getKey())
            ->limit(1);

        $openTasksCount = Task::query()
            ->visibleTo($viewer)
            ->whereColumn('tasks.project_id', 'projects.id')
            ->where('tasks.status', '!=', TaskStatus::Completed->value)
            ->selectRaw('count(*)');

        return Project::query()
            ->visibleTo($viewer)
            ->whereNull('projects.archived_at')
            ->whereExists(fn (QueryBuilder $query) => $query
                ->from('project_user')
                ->whereColumn('project_user.project_id', 'projects.id')
                ->where('project_user.user_id', $viewer->getKey())
                ->whereNotNull('project_user.starred_at'))
            ->with('company')
            ->addSelect(['open_tasks_count' => $openTasksCount])
            ->orderByDesc($starredAt)
            ->orderBy('projects.name')
            ->limit($limit)
            ->get();
    }
}
