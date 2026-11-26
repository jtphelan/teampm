<?php

namespace App\Actions\Admin\Invitations;

use App\Models\Invitation;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

class RevokeInvitation
{
    /**
     * Delete an invitation, so its link stops working.
     *
     * @throws AuthorizationException when the actor may not manage invitations
     */
    public function handle(User $actor, Invitation $invitation): void
    {
        Gate::forUser($actor)->authorize('delete', $invitation);

        $invitation->delete();
    }
}
