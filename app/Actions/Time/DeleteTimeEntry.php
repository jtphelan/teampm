<?php

namespace App\Actions\Time;

use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

class DeleteTimeEntry
{
    /**
     * Delete a time entry for good.
     *
     * @throws AuthorizationException when the actor may not delete the entry (subcontractors may only delete their own)
     */
    public function handle(User $actor, TimeEntry $timeEntry): void
    {
        Gate::forUser($actor)->authorize('delete', $timeEntry);

        $timeEntry->delete();
    }
}
