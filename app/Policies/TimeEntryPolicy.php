<?php

namespace App\Policies;

use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use App\Policies\Concerns\DeniesInactiveUsers;
use Illuminate\Auth\Access\Response;

class TimeEntryPolicy
{
    use DeniesInactiveUsers;

    public function __construct(private TaskPolicy $tasks) {}

    /**
     * Admins and subcontractors may list time; the list itself goes through TimeEntry::visibleTo().
     */
    public function viewAny(User $user): Response
    {
        return $user->isClient() ? Response::denyAsNotFound() : Response::allow();
    }

    public function viewReports(User $user): Response
    {
        return $user->isAdmin() ? Response::allow() : Response::denyAsNotFound();
    }

    /**
     * Admins see every entry and subcontractors their own. Time does not exist for clients.
     */
    public function view(User $user, TimeEntry $timeEntry): Response
    {
        return $user->isAdmin() || ($user->isSubcontractor() && $timeEntry->user()->is($user))
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function create(User $user, Task $task): Response
    {
        return $this->tasks->trackTime($user, $task);
    }

    public function update(User $user, TimeEntry $timeEntry): Response
    {
        return $this->view($user, $timeEntry);
    }

    public function delete(User $user, TimeEntry $timeEntry): Response
    {
        return $this->view($user, $timeEntry);
    }
}
