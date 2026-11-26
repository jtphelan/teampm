<?php

namespace App\Actions\Dashboard;

use App\Enums\TaskStatus;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * The viewer's own tasks for the dashboard and My Work: tasks assigned to them or created by them, seen through
 * Task::visibleTo() and limited to active (unarchived) projects.
 */
class MyTasks
{
    public const string ASSIGNED = 'assigned';

    public const string CREATED = 'created';

    /**
     * The ways My Work lists the viewer's tasks.
     *
     * @var list<string>
     */
    public const array TABS = [self::ASSIGNED, self::CREATED];

    /**
     * The visible tasks assigned to the viewer, or (for "created") the ones they created.
     *
     * @return Builder<Task>
     */
    public function query(User $viewer, string $tab = self::ASSIGNED): Builder
    {
        $query = Task::query()
            ->visibleTo($viewer)
            ->whereIn('tasks.project_id', Project::query()->whereNull('archived_at')->select('projects.id'));

        return $tab === self::CREATED
            ? $query->where('tasks.creator_id', $viewer->getKey())
            : $query->whereHas('assignees', fn (Builder $assignees) => $assignees->whereKey($viewer->getKey()));
    }

    /**
     * The visible tasks assigned to the viewer that are not completed.
     *
     * @return Builder<Task>
     */
    public function openAssigned(User $viewer): Builder
    {
        return $this->query($viewer)->where('tasks.status', '!=', TaskStatus::Completed->value);
    }

    /**
     * Soonest due first and undated last, then the highest priority, then by title.
     *
     * @param  Builder<Task>  $query
     * @return Builder<Task>
     */
    public function orderByDueDate(Builder $query): Builder
    {
        return $query
            ->orderByRaw('tasks.due_on is null')
            ->orderBy('tasks.due_on')
            ->orderByDesc('tasks.priority')
            ->orderBy('tasks.title')
            ->orderBy('tasks.id');
    }

    /**
     * Load what a task row shows: its project, its list and the assignees the viewer may see (User::canSee). People
     * the viewer may not see are dropped rather than masked, so a row never hints at them.
     *
     * @param  Collection<int, Task>  $tasks
     * @return Collection<int, Task>
     */
    public function loadForRows(Collection $tasks, User $viewer): Collection
    {
        $tasks->load([
            'project',
            'taskList',
            'assignees' => fn (BelongsToMany $assignees) => $assignees->orderBy('users.name'),
        ]);

        return $tasks->each(fn (Task $task) => $task->setRelation(
            'assignees',
            $task->assignees->filter(fn (User $assignee): bool => $viewer->canSee($assignee))->values(),
        ));
    }

    /**
     * Counts of the viewer's open assigned tasks: all of them, the overdue ones, and the ones due from today to Sunday.
     *
     * @return array{open: int, overdue: int, due_this_week: int}
     */
    public function stats(User $viewer, DueDateWindow $window): array
    {
        $row = $this->openAssigned($viewer)
            ->toBase()
            ->selectRaw(
                'count(*) as open_count, '
                .'coalesce(sum(case when tasks.due_on < ? then 1 else 0 end), 0) as overdue_count, '
                .'coalesce(sum(case when tasks.due_on >= ? and tasks.due_on < ? then 1 else 0 end), 0) as due_this_week_count',
                [$window->todayDate(), $window->todayDate(), $window->nextWeekDate()],
            )
            ->first();

        return [
            'open' => (int) ($row->open_count ?? 0),
            'overdue' => (int) ($row->overdue_count ?? 0),
            'due_this_week' => (int) ($row->due_this_week_count ?? 0),
        ];
    }
}
