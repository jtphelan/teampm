<?php

namespace App\Policies;

use App\Enums\AttachmentAudience;
use App\Models\Activity;
use App\Models\User;
use App\Policies\Concerns\ChecksProjectAccess;
use App\Policies\Concerns\DeniesInactiveUsers;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class ActivityPolicy
{
    use ChecksProjectAccess, DeniesInactiveUsers;

    /**
     * An activity is visible to someone who may access its project, belongs to its audience, and may view every
     * record it points at, through that record's own policy. Admins also see the history of trashed tasks.
     * Activity::visibleTo() applies the same rules to a query.
     */
    public function view(User $user, Activity $activity): Response
    {
        if (! in_array($activity->audience, AttachmentAudience::visibleTo($user), true)
            || ! $this->canAccessProject($user, $activity->project_id)) {
            return Response::denyAsNotFound();
        }

        foreach (Activity::REFERENCES as $column => $relation) {
            if ($activity->getAttribute($column) === null || ($column === 'task_id' && $user->isAdmin())) {
                continue;
            }

            $record = $activity->loadMissing($relation)->getRelation($relation);

            if (! $record instanceof Model || Gate::forUser($user)->denies('view', $record)) {
                return Response::denyAsNotFound();
            }
        }

        return Response::allow();
    }
}
