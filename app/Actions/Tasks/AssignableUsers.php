<?php

namespace App\Actions\Tasks;

use App\Actions\Comments\NotifiableUsers;
use App\Enums\Side;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * The people a task can be assigned to, as the task flyout, the list's inline editor and the New task modal offer them.
 */
class AssignableUsers
{
    public function __construct(private NotifiableUsers $notifiableUsers) {}

    /**
     * The active users who can view the task (on either side) and whom the viewer may see, ordered by name. Nobody is
     * offered to a viewer who may not assign the task.
     *
     * @return Collection<int, User>
     */
    public function for(Task $task, User $viewer): Collection
    {
        if ($viewer->cannot('assign', $task)) {
            return new Collection;
        }

        return $this->forNewTask($task, $viewer);
    }

    /**
     * The same people for a task that is being created (an unsaved draft from CreateTask::draft()). Anyone who may
     * create a task may assign it; the viewer's own view of people limits who is offered: clients never get
     * subcontractors and subcontractors never get clients.
     *
     * @return Collection<int, User>
     */
    public function forNewTask(Task $task, User $viewer): Collection
    {
        return $this->notifiableUsers->for($task, Side::Client)
            ->merge($this->notifiableUsers->for($task, Side::Subcontractor))
            ->filter(fn (User $user): bool => $viewer->canSee($user))
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }
}
