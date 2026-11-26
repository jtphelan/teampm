<?php

namespace App\Actions\Dashboard;

use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The admin dashboard's review queues, in active (unarchived) projects. Anyone but an admin gets an empty queue.
 */
class ReviewQueues
{
    /**
     * How far back a request still needs triage.
     */
    public const int TRIAGE_DAYS = 30;

    /**
     * Requests from the last 30 days that still carry the hidden flag CreateTask set when a client or subcontractor
     * created them (a client's task hidden from subcontractors, a subcontractor's hidden from clients), so an admin
     * can review them and un-hide them for the other side. Newest first.
     *
     * @return Builder<Task>
     */
    public function needsTriage(User $viewer): Builder
    {
        return $this->tasks($viewer)
            ->where('tasks.created_at', '>=', now()->subDays(self::TRIAGE_DAYS))
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query
                    ->where('tasks.hidden_from_subcontractors', true)
                    ->whereHas('creator', fn (Builder $creator) => $creator->where('users.type', UserType::Client->value)))
                ->orWhere(fn (Builder $query) => $query
                    ->where('tasks.hidden_from_clients', true)
                    ->whereHas('creator', fn (Builder $creator) => $creator->where('users.type', UserType::Subcontractor->value))))
            ->latest('tasks.created_at')
            ->orderByDesc('tasks.id');
    }

    /**
     * Tasks waiting in QA, most recently updated first.
     *
     * @return Builder<Task>
     */
    public function inQualityAssurance(User $viewer): Builder
    {
        return $this->tasks($viewer)
            ->where('tasks.status', TaskStatus::QualityAssurance->value)
            ->latest('tasks.updated_at')
            ->orderByDesc('tasks.id');
    }

    /**
     * @return Builder<Task>
     */
    private function tasks(User $viewer): Builder
    {
        $query = Task::query()
            ->visibleTo($viewer)
            ->whereIn('tasks.project_id', Project::query()->whereNull('archived_at')->select('projects.id'));

        return $viewer->isAdmin() ? $query : $query->whereRaw('1 = 0');
    }
}
